<?php

namespace Tests\Feature\Reports;

use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\Stock;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Reports that were empty, left something out of the total, or put a bill on the wrong day. */
class ReportFiguresTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private int $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(3);
        $this->store = $this->fixture['store']->id;
        Sanctum::actingAs($this->fixture['user']);
        $this->withHeader('X-Company-Scope-Id', (string) $this->store);
    }

    private function sell(int $item = 0, float $price = 100): int
    {
        return $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => $price,
            'items' => [[...$this->fixture['items'][$item], 'price' => $price]]])->assertCreated()->json('data.id');
    }

    public function test_a_cancelled_bill_is_listed_from_the_change_log(): void
    {
        $id = $this->sell();
        $this->deleteJson("/api/pos-sales/$id")->assertOk();

        $rows = $this->getJson('/api/sales-reports/store/cancelled_bills')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertEquals(100, $rows[0]['amount']);
        $this->assertEquals(1, $rows[0]['total_qty']);
        $this->assertSame($this->fixture['user']->name, $rows[0]['cancelled_by']);
        foreach (['date', 'month', 'document', 'cancelled_by', 'location'] as $layout) {
            $totals = $this->getJson("/api/sales-reports/summary/cancelled_bills?layout=$layout")->assertOk()->json('data.totals');
            $this->assertEquals(['documents' => 1, 'amount' => 100], $totals, $layout);
        }
        DB::table('audit_logs')->update(['store_id' => $this->store + 1]);
        $this->getJson('/api/sales-reports/store/cancelled_bills')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_cancelled_purchase_return_is_listed_from_the_change_log(): void
    {
        $supplier = Supplier::create(['name' => 'Mill', 'code' => 'RF-1', 'store_id' => $this->store, 'is_active' => true]);
        $return = PurchaseReturn::create(['store_id' => $this->store, 'supplier_id' => $supplier->id, 'return_no' => 'PR-7', 'return_date' => '2026-12-01',
            'total_amount' => 250, 'status' => 'COMPLETED', 'reason' => 'Damaged', 'created_by' => $this->fixture['user']->id]);
        $return->delete();

        $this->getJson('/api/warehouse-reports/data/cancelled_returns')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.return_no', 'PR-7')->assertJsonPath('data.0.supplier', 'Mill')->assertJsonPath('data.0.return_date', '2026-12-01');
        $this->assertEquals(250, $this->getJson('/api/warehouse-reports/summary/cancelled_purchase_returns?layout=date')->assertOk()->json('data.totals.amount'));
    }

    public function test_stock_transactions_lists_each_movement_with_its_document(): void
    {
        $this->sell();
        $row = $this->getJson('/api/warehouse-reports/data/stock_transactions')->assertOk()->json('data.0');
        $this->assertSame(['Stock out', 'POS bill'], [$row['movement'], $row['document']]);
        $this->assertEquals(1, $row['qty']);
        $this->assertNotSame('-', $row['document_no']);
    }

    public function test_money_received_on_a_credit_bill_is_listed(): void
    {
        $id = $this->sell();
        $this->getJson('/api/sales-reports/store/credit_collections')->assertOk()->assertJsonCount(0, 'data');
        DB::table('pos_sales')->where('id', $id)->update(['is_credit' => true]);
        $row = $this->getJson('/api/sales-reports/store/credit_collections')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertEquals([100, 0], [$row['received'], $row['balance']]);
    }

    public function test_pivot_totals_cover_what_is_not_shown(): void
    {
        foreach ([500, 300, 200] as $index => $price) {
            DB::table('pos_sales')->where('id', $this->sell($index, $price))->update(['payment_mode' => ['CASH', 'CARD', 'UPI'][$index]]);
        }
        $pivot = $this->getJson('/api/sales-pivot?row_by=payment_mode&column_by=month&measure=revenue&row_limit=1')->assertOk()->json();
        $this->assertEquals(1000, $pivot['grandTotal']);
        $this->assertSame('Others (2 more)', $pivot['rows'][1]['label']);
        $this->assertEquals(['CASH' => 500, '__others__' => 500], $pivot['rowTotals']);
        $this->assertEquals([1000], array_values($pivot['colTotals']));

        $shown = $this->getJson('/api/sales-pivot?row_by=payment_mode&column_by=month&measure=revenue')->assertOk()->json();
        $this->assertCount(3, $shown['rows']); // Everything fits: no Others.
    }

    public function test_stock_and_purchase_pivots_total_everything(): void
    {
        $whole = (float) Stock::where('store_id', $this->store)->sum('quantity');
        $this->assertEquals($whole, $this->getJson('/api/stock-pivot?row_by=category&column_by=brand&measure=qty&row_limit=1&column_limit=1')->assertOk()->json('grandTotal'));

        $purchase = fn (string $supplier) => DB::table('direct_purchases')->insertGetId(['store_id' => $this->store, 'purchase_no' => "P-$supplier", 'supplier_name' => $supplier,
            'purchase_date' => '2026-12-01', 'total_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $bills = [$purchase('A'), $purchase('B')];
        foreach (Product::orderBy('id')->take(3)->get() as $index => $product) {
            DB::table('direct_purchase_items')->insert(['direct_purchase_id' => $bills[$index % 2], 'product_id' => $product->id, 'quantity' => 1, 'qty' => 1, 'cost' => 100 * ($index + 1), 'cost_price' => 100 * ($index + 1),
                'created_at' => now(), 'updated_at' => now()]);
        }
        $pivot = $this->getJson('/api/supplier-product-analytics?row_by=product&measure=amount&row_limit=1&column_limit=1')->assertOk()->json();
        $this->assertEquals(600, $pivot['grandTotal']);
        $this->assertEquals(600, array_sum($pivot['rowTotals']));
        $this->assertEquals(600, array_sum($pivot['colTotals']));
        $this->assertEquals(600, array_sum(array_map('array_sum', $pivot['cells'])));
    }

    public function test_a_bill_just_after_midnight_in_india_counts_on_that_day(): void
    {
        // 1 December 00:30 in India is still 30 November in UTC.
        DB::table('pos_sales')->where('id', $this->sell())->update(['sale_date' => '2026-11-30 19:00:00']);

        $summary = fn (string $layout, string $from, string $to) => $this->getJson("/api/sales-reports/summary/sale_lines?layout=$layout&from=$from&to=$to")->assertOk()->json('data.rows');
        $this->assertSame('2026-12-01', $summary('date', '2026-12-01', '2026-12-31')[0]['label']);
        $this->assertSame('2026-12', $summary('month', '2026-12-01', '2026-12-31')[0]['label']);
        $this->assertSame('2026-12-01', $summary('bill', '2026-12-01', '2026-12-31')[0]['bill_date']);
        $this->assertSame([], $summary('date', '2026-11-01', '2026-11-30'));
        $this->assertSame('2026-12', $this->getJson('/api/sales-pivot?row_by=month&column_by=store&measure=revenue')->assertOk()->json('rows.0.label'));
    }

    public function test_transfer_times_are_the_time_in_india(): void
    {
        DB::table('stock_outwards')->insert(['source_store_id' => $this->store, 'target_store_id' => $this->store, 'outward_no' => 'T-1', 'outward_date' => '2026-12-25',
            'status' => 'IN_TRANSIT', 'dispatched_at' => '2026-12-25 06:46:00', 'created_by' => $this->fixture['user']->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson('/api/warehouse-reports/data/outwards')->assertOk()->assertJsonPath('data.0.dispatched_at', '2026-12-25 12:16');
    }

    public function test_deliveries_can_be_summarised(): void
    {
        foreach (['status', 'date', 'customer', 'delivered_by', 'month', 'location'] as $layout) {
            $this->getJson("/api/sales-reports/summary/deliveries?layout=$layout")->assertOk();
        }
    }

    public function test_purchase_tax_covers_invoice_entry_bills_once_and_counts_bills_not_numbers(): void
    {
        $supplier = fn (string $name) => $this->postJson('/api/suppliers', ['name' => $name, 'code' => strtoupper($name)])->assertCreated()->json('data.id');
        [$mill, $loom] = [$supplier('Mill'), $supplier('Loom')];
        $tax = DB::table('taxes')->insertGetId(['store_id' => $this->store, 'name' => 'GST 5', 'code' => 'GST5', 'rate' => 5, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $lr = $this->postJson('/api/transport-entries', ['lr_no' => 'LR-1'])->assertCreated()->json('data.id');
        $enter = fn (string $no) => $this->postJson('/api/invoices', ['transportEntryId' => $lr, 'supplierId' => $mill, 'invoiceNo' => $no, 'invoiceDate' => '2026-12-20', 'entryDate' => '2026-12-20',
            'baseAmount' => 1500, 'discount' => 100, 'taxCharges' => 105, 'netAmount' => 1505, 'items' => [
                ['type' => 'Amount', 'amountOn' => 1000, 'disPerc' => 10, 'discount' => 100, 'taxId' => $tax, 'taxPerc' => 5, 'netAmount' => 945],
                ['type' => 'Amount', 'amountOn' => 500, 'discount' => 0, 'taxId' => null, 'taxPerc' => 12, 'netAmount' => 560]]])->assertCreated()->json('data.id');
        $enter('B-1');
        DB::table('purchase_invoices')->where('id', $enter('B-2'))->update(['status' => 'CANCELLED']);
        // An invoice read from a picture keeps both its product lines and its amounts by tax.
        $read = $enter('B-3');
        DB::table('purchase_invoice_items')->insert(['purchase_invoice_id' => $read, 'product_id' => Product::value('id'), 'quantity' => 1, 'rate' => 200,
            'tax_id' => $tax, 'tax_amount' => 10, 'total' => 210, 'created_at' => now(), 'updated_at' => now()]);
        // Two suppliers' bills with one number.
        foreach ([$mill, $loom] as $from) {
            DB::table('direct_purchases')->insert(['store_id' => $this->store, 'supplier_id' => $from, 'purchase_no' => "DP-$from", 'invoice_no' => '77', 'purchase_date' => '2026-12-21',
                'bill_value' => 100, 'tax_lines' => json_encode([['taxTypeName' => 'GST 5', 'taxPerc' => 5, 'taxValue' => 100, 'taxAmount' => 5]]), 'created_at' => now(), 'updated_at' => now()]);
        }

        $rows = collect($this->getJson('/api/warehouse-reports/data/purchase_tax?all=true')->assertOk()->json('data'));
        $of = fn (string $no) => $rows->where('bill_no', $no)->map(fn ($row) => [$row['tax_name'], (float) $row['rate'], (float) $row['taxable'], (float) $row['tax']])->values()->all();
        $this->assertSame([['GST 5', 5.0, 900.0, 45.0], ['-', 12.0, 500.0, 60.0]], $of('B-1'));
        $this->assertSame([], $of('B-2'));
        $this->assertSame([['GST 5', 5.0, 200.0, 10.0]], $of('B-3'));
        $this->assertArrayNotHasKey('document', $rows->first());

        $five = collect($this->getJson('/api/warehouse-reports/data/purchase_tax_summary?all=true')->assertOk()->json('data'))->firstWhere('rate', 5);
        $this->assertEquals([4, 1300, 65], [$five['bills'], $five['taxable'], $five['tax']]);
    }
}
