<?php

namespace Tests\Feature\Reports;

use App\Models\Customer;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Reports add up every record of a shop with more than 2,000 of them: batches joined together must equal SQL. */
class WholeListTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(2);
        Sanctum::actingAs($this->fixture['user']);
    }

    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    /** 2,300 bills with one line each, plus one of another store that must never be counted. */
    private function bills(): int
    {
        $storeId = $this->fixture['store']->id;
        $other = Store::create(['name' => 'Other Store', 'code' => 'WL-OS', 'is_active' => true]);
        $line = $this->fixture['items'][0];
        $productId = $line['productId'] ?? $line['product_id'];
        $sales = $items = [];
        foreach (range(1, 2301) as $n) {
            $sales[] = ['id' => $n, 'store_id' => $n === 2301 ? $other->id : $storeId, 'user_id' => $this->fixture['user']->id, 'invoice_no' => "WL-$n", 'sale_date' => now(), 'grand_total' => $n + 0.25, 'subtotal' => $n, 'paid_amount' => $n, 'status' => 'PAID', 'payment_mode' => 'CASH'];
            $items[] = ['pos_sale_id' => $n, 'product_id' => $productId, 'quantity' => 1.5, 'selling_price' => $n, 'subtotal' => $n, 'cost_price' => 2, 'tax_amount' => 0.25];
        }
        $this->insert('pos_sales', $sales);
        $this->insert('pos_sale_items', $items);

        return $storeId;
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: int} every row, and the replies it took */
    private function readAll(string $url): array
    {
        $rows = [];
        $before = null;
        $replies = 0;
        do {
            $reply = $this->getJson($url.(str_contains($url, '?') ? '&' : '?').'all=true&batch=1'.($before ? "&before_id=$before" : ''))->assertOk()->json();
            array_push($rows, ...$reply['data']);
            $before = $reply['next_before_id'];
            $replies++;
        } while ($before && $replies < 50);

        return [$rows, $replies];
    }

    public function test_the_sales_reports_receive_every_bill_and_line_of_the_store(): void
    {
        $storeId = $this->bills();
        [$rows, $replies] = $this->readAll('/api/pos-sales?view=report');

        $this->assertSame(3, $replies);
        $this->assertCount(2300, array_unique(array_column($rows, 'id')));
        $this->assertCount(2300, $rows);
        $this->assertEquals((float) DB::table('pos_sales')->where('store_id', $storeId)->sum('grand_total'), array_sum(array_column($rows, 'grand_total')));
        $lines = array_merge(...array_column($rows, 'items'));
        $sql = DB::table('pos_sale_items as i')->join('pos_sales as s', 's.id', '=', 'i.pos_sale_id')->where('s.store_id', $storeId);
        foreach (['quantity', 'subtotal', 'cost_price', 'tax_amount'] as $field) {
            $this->assertEquals((float) (clone $sql)->sum("i.$field"), array_sum(array_column($lines, $field)), $field);
        }
        $this->assertNotEmpty($lines[0]['product']['name']);
    }

    public function test_the_light_report_bill_carries_the_same_values_as_the_full_one(): void
    {
        $this->bills();
        $full = $this->getJson('/api/pos-sales?all=true&batch=1')->assertOk()->json('data.0');
        $light = $this->getJson('/api/pos-sales?all=true&batch=1&view=report')->assertOk()->json('data.0');

        foreach (array_keys(array_filter($light, fn ($value) => ! is_array($value))) as $field) {
            $this->assertEquals($full[$field], $light[$field], $field);
        }
        foreach (['quantity', 'cost_price', 'selling_price', 'tax_rate', 'discount', 'tax_amount', 'subtotal', 'sales_man_name'] as $field) {
            $this->assertEquals($full['items'][0][$field], $light['items'][0][$field], $field);
        }
        $this->assertSame($full['items'][0]['product']['name'], $light['items'][0]['product']['name']);
    }

    public function test_one_reply_says_when_it_left_records_out(): void
    {
        $this->bills();
        $this->getJson('/api/pos-sales?all=true')->assertOk()->assertJsonCount(2000, 'data')
            ->assertJsonPath('capped', true)->assertJsonPath('total_records', 2300);
        $this->getJson('/api/barcodes?all=true')->assertOk()->assertJsonMissingPath('capped');
    }

    public function test_masters_and_stock_labels_are_read_in_full(): void
    {
        $have = Customer::count();
        $labels = DB::table('barcodes')->count();
        $productId = DB::table('products')->value('id');
        $this->insert('customers', array_map(fn ($n) => [...['code' => "WL-C$n", 'name' => "Customer $n", 'phone' => (string) (7000000000 + $n)], ...(DB::getSchemaBuilder()->hasColumn('customers', 'store_id') ? ['store_id' => $this->fixture['store']->id] : [])], range(1, 2100)));
        $this->insert('barcodes', array_map(fn ($n) => ['barcode' => "WL-LABEL-$n", 'product_id' => $productId, 'product_name' => 'Label', 'mrp' => 10, 'selling_price' => 10, 'final_price' => 10, 'is_active' => true], range(1, 2100)));

        $this->assertCount($have + 2100, $this->readAll('/api/customers')[0]);
        foreach (['/api/barcodes/physical-stock', '/api/barcodes/physical-stock?view=picker'] as $url) {
            [$rows] = $this->readAll($url);
            $this->assertCount($labels + 2100, array_unique(array_column($rows, 'barcode')), $url);
            $this->assertArrayHasKey('qty', $rows[0]);
        }
    }

    public function test_a_batch_of_large_documents_is_cut_by_its_lines(): void
    {
        $storeId = $this->bills();
        $productId = DB::table('pos_sale_items')->value('product_id');
        // The three newest bills of this store get 1,600 lines each: only one fits beside another's.
        $this->insert('pos_sale_items', array_map(fn ($n) => ['pos_sale_id' => 2298 + $n % 3, 'product_id' => $productId, 'quantity' => 1, 'selling_price' => 1, 'subtotal' => 1, 'cost_price' => 1], range(0, 4799)));

        $first = $this->getJson('/api/pos-sales?all=true&batch=1')->assertOk()->assertJsonCount(1, 'data')->json();
        $this->assertSame(2300, $first['next_before_id']);
        [$rows] = $this->readAll('/api/pos-sales');
        $this->assertCount(2300, array_unique(array_column($rows, 'id')));
        $this->assertEquals((float) DB::table('pos_sales')->where('store_id', $storeId)->sum('grand_total'), array_sum(array_column($rows, 'grand_total')));
    }

    public function test_supplier_dues_count_every_open_bill(): void
    {
        $supplierId = DB::table('suppliers')->insertGetId(['code' => 'WL-S1', 'name' => 'Dues Supplier']);
        $this->insert('purchase_invoices', array_map(fn ($n) => ['store_id' => $this->fixture['store']->id, 'supplier_id' => $supplierId, 'invoice_no' => "DUE-$n", 'invoice_date' => '2026-10-01',
            'grand_total' => 10, 'paid_amount' => 4, 'payment_status' => 'PARTIAL'], range(1, 2100)));

        $this->getJson('/api/supplier-payments/pending?all=true')->assertOk()->assertJsonCount(2100, 'data')->assertJsonPath('totalPayable', 12600);
        $this->getJson('/api/supplier-payments/pending')->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('totalPayable', 12600);
    }
}
