<?php

namespace Tests\Feature\Warehouse;

use App\Models\Product;
use App\Models\Tax;
use App\Services\Accounting\StockValuation;
use App\Services\Inventory\StockService;
use App\Support\BusinessDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Goods bought with "Jump" sizes: each size goes into stock under the variant its labels carry. */
class DirectPurchaseSizeStockTest extends TestCase
{
    use RefreshDatabase;

    private int $store;

    private int $supplier;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $this->store = (int) $fixture['store']->id;
        $this->supplier = $this->postJson('/api/suppliers', ['name' => 'Size Mill', 'code' => 'SZ-MILL'])->assertCreated()->json('data.id');
        $this->product = Product::create(['company_id' => $this->store, 'name' => 'Shirt', 'code' => 'SHIRT', 'selling_mode' => 'PIECE', 'is_active' => true])->id;
        $group = DB::table('size_groups')->insertGetId(['name' => 'Shirts', 'code' => 'SH', 'company_id' => $this->store]);
        foreach (['S', 'M', 'L'] as $size) {
            DB::table('sizes')->insert(['name' => $size, 'code' => $size, 'company_id' => $this->store, 'size_group_id' => $group]);
        }
    }

    /** The purchase form's own shape. @param  array<string, array{0: int, 1: float}>  $sizes  size => [qty, cost] */
    private function payload(array $sizes, array $more = []): array
    {
        $qty = array_sum(array_column($sizes, 0));
        $value = array_sum(array_map(fn ($row) => $row[0] * $row[1], $sizes));
        $details = array_map(fn ($size, $row) => ['size' => (string) $size, 'qty' => $row[0], 'cost' => $row[1], 'mrp' => 100, 'purchaseTaxPerc' => 0], array_keys($sizes), $sizes);

        return ['companyId' => $this->store, 'supplierId' => $this->supplier, 'invoiceNo' => 'JUMP-1', 'invoiceDate' => BusinessDay::today(),
            'taxLines' => [], 'billValue' => $value, 'total' => $value, 'items' => [['sNo' => 1, 'productId' => $this->product, 'size' => 'Jump',
                'qty' => $qty, 'cost' => round($value / $qty, 2), 'price' => 100, 'amount' => $qty * 100, 'jumpDetails' => $details]], ...$more];
    }

    /** What the Barcode page sends for every size of the purchase: a blank design is "-" there. */
    private function label(int $purchase): void
    {
        $rows = [];
        foreach ($this->getJson("/api/direct-purchases/$purchase")->assertOk()->json('data.items') as $item) {
            foreach ($item['jump_details'] ?: [null] as $index => $size) {
                $rows[] = ['sourceItemId' => $item['id'].($size ? ":$index" : ''), 'directPurchaseItemId' => $item['id'], ...($size ? ['jumpDetailIndex' => $index] : []),
                    'productId' => $item['product_id'], 'brandId' => null, 'colorId' => null, 'productName' => 'Shirt', 'size' => $size['size'] ?? $item['size'] ?? '-',
                    'designNo' => $item['design_no'] ?: '-', 'qty' => (int) ($size['qty'] ?? $item['qty']), 'mrp' => 100, 'sellingPrice' => 100, 'finalPrice' => 100];
            }
        }
        $this->postJson('/api/barcodes/generate', ['directPurchaseId' => $purchase, 'codeType' => 'barcode', 'items' => $rows])->assertOk();
    }

    /** @return array<string, float> size => pieces in stock; '' holds what has no size */
    private function stock(): array
    {
        return DB::table('stocks as s')->leftJoin('product_variants as v', 'v.id', '=', 's.variant_id')->leftJoin('sizes as z', 'z.id', '=', 'v.size_id')
            ->where('s.product_id', $this->product)->where('s.quantity', '!=', 0)->orderBy('z.id')->get(['z.name', 's.quantity'])
            ->groupBy(fn ($row) => (string) $row->name)->map(fn ($rows) => (float) $rows->sum('quantity'))->all();
    }

    /** @return array<string, list<float>> size => [received, left, cost] of the purchase's batches */
    private function batches(int $purchase): array
    {
        return DB::table('stock_batches as b')->join('product_variants as v', 'v.id', '=', 'b.variant_id')->leftJoin('sizes as z', 'z.id', '=', 'v.size_id')
            ->where('b.reference_type', 'DIRECT_PURCHASE')->where('b.reference_id', $purchase)->where('b.received_qty', '>', 0)->orderBy('z.id')->orderBy('b.id')
            ->get(['z.name', 'b.received_qty', 'b.remaining_qty', 'b.cost_price'])
            ->mapWithKeys(fn ($row) => [(string) $row->name => [(float) $row->received_qty, (float) $row->remaining_qty, (float) $row->cost_price]])->all();
    }

    private function sizeVariant(string $size): int
    {
        return (int) DB::table('product_variants as v')->join('sizes as z', 'z.id', '=', 'v.size_id')->where('v.product_id', $this->product)->where('z.name', $size)->value('v.id');
    }

    private function sell(string $size, int $qty = 1): void
    {
        app(StockService::class)->adjust($this->store, $this->product, $this->sizeVariant($size), -$qty, 'POS_SALE', 9001);
    }

    private function buy(array $sizes = ['M' => [4, 60], 'L' => [6, 70]]): int
    {
        $id = $this->postJson('/api/direct-purchases', $this->payload($sizes))->assertCreated()->json('data.id');
        $this->label($id);

        return $id;
    }

    /** A purchase as it was booked before: every piece on the line's own variant, which has no size. */
    private function buyTheOldWay(): int
    {
        $id = $this->postJson('/api/direct-purchases', $this->payload(['M' => [4, 60], 'L' => [6, 70]]))->assertCreated()->json('data.id');
        $line = DB::table('direct_purchase_items')->where('direct_purchase_id', $id)->first();
        app(StockService::class)->adjust($this->store, $this->product, (int) $line->variant_id, (float) $line->qty, 'DIRECT_PURCHASE', $id, (float) $line->cost);
        DB::table('direct_purchases')->where('id', $id)->update(['stock_applied' => true]);

        return $id;
    }

    public function test_every_size_is_in_stock_under_the_variant_its_labels_carry(): void
    {
        $worth = StockValuation::at($this->store, BusinessDay::today());
        $id = $this->buy();
        $this->assertSame(['M' => 4.0, 'L' => 6.0], $this->stock());
        $this->assertSame(['M' => [4.0, 4.0, 60.0], 'L' => [6.0, 6.0, 70.0]], $this->batches($id));
        $this->assertSame(660.0, StockValuation::at($this->store, BusinessDay::today()) - $worth, 'closing stock: 4 x 60 and 6 x 70');
        foreach (['M' => 4, 'L' => 6] as $size => $pieces) {
            $labels = DB::table('barcodes')->where('direct_purchase_id', $id)->where('size', $size);
            $this->assertSame([$this->sizeVariant($size)], (clone $labels)->distinct()->pluck('variant_id')->map(fn ($v) => (int) $v)->all());
            $this->getJson('/api/pos-sales/barcode-lookup?barcode='.$labels->value('barcode'))->assertOk()->assertJsonPath('data.stock_qty', $pieces);
        }
        // Saved again, and labelled again: nothing is added twice.
        $this->putJson("/api/direct-purchases/$id", ['invoiceWorkflowStatus' => 'invoice_completed'])->assertOk();
        $this->label($id);
        $this->assertSame(['M' => 4.0, 'L' => 6.0], $this->stock());
    }

    public function test_an_edit_after_a_sale_moves_the_difference_and_a_delete_needs_the_goods_back(): void
    {
        $id = $this->buy();
        $this->sell('M');
        $this->putJson("/api/direct-purchases/$id", $this->payload(['M' => [5, 60], 'L' => [6, 75]]))->assertOk();
        $this->assertSame(['M' => 4.0, 'L' => 6.0], $this->stock());
        $this->assertSame(['L' => [6.0, 6.0, 75.0]], array_slice($this->batches($id), -1, null, true), 'a corrected cost is the cost of the goods in stock');
        $this->assertSame([5.0, 4.0], [$this->batchSum($id, 'M', 'received_qty'), $this->batchSum($id, 'M', 'remaining_qty')]);

        // Fewer than were sold cannot be: 3 M are left after the sale of one, so M cannot go below 1.
        $this->putJson("/api/direct-purchases/$id", $this->payload(['M' => [1, 60], 'L' => [6, 75]]))->assertOk();
        $this->assertSame(['L' => 6.0], $this->stock());
        $this->putJson("/api/direct-purchases/$id", $this->payload(['L' => [6, 75]]))->assertStatus(422);
        $this->deleteJson("/api/direct-purchases/$id")->assertStatus(422);
        $this->assertSame(['L' => 6.0], $this->stock());

        $this->sell('M', -1); // The sale is taken back.
        $this->deleteJson("/api/direct-purchases/$id")->assertOk();
        $this->assertSame([], $this->stock());
    }

    private function batchSum(int $purchase, string $size, string $column): float
    {
        return (float) DB::table('stock_batches')->where('reference_type', 'DIRECT_PURCHASE')->where('reference_id', $purchase)->where('variant_id', $this->sizeVariant($size))->sum($column);
    }

    public function test_a_size_added_taken_out_or_changed_in_an_edit(): void
    {
        $id = $this->buy();
        $this->putJson("/api/direct-purchases/$id", $this->payload(['S' => [2, 50], 'L' => [6, 70]]))->assertOk();
        $this->assertSame(['S' => 2.0, 'L' => 6.0], $this->stock());
        $this->assertSame(['S' => [2.0, 2.0, 50.0], 'L' => [6.0, 6.0, 70.0]], $this->batches($id));
        foreach ([3, 9, 4] as $large) {
            $this->putJson("/api/direct-purchases/$id", $this->payload(['L' => [$large, 70]]))->assertOk();
            $this->assertSame(['L' => (float) $large], $this->stock());
            $this->assertSame([(float) $large, (float) $large], [$this->batchSum($id, 'L', 'received_qty'), $this->batchSum($id, 'L', 'remaining_qty')]);
        }
        $this->deleteJson("/api/direct-purchases/$id")->assertOk();
        $this->assertSame([], $this->stock());
    }

    public function test_a_purchase_booked_without_sizes_is_taken_back_the_way_it_was_booked(): void
    {
        $id = $this->buyTheOldWay();
        $this->assertSame(['' => 10.0], $this->stock());
        $this->putJson("/api/direct-purchases/$id", ['invoiceWorkflowStatus' => 'invoice_completed'])->assertOk();
        $this->assertSame(['' => 10.0], $this->stock(), 'left as it is until its goods are changed');
        $this->deleteJson("/api/direct-purchases/$id")->assertOk();
        $this->assertSame([], $this->stock());

        $id = $this->buyTheOldWay();
        $this->putJson("/api/direct-purchases/$id", $this->payload(['M' => [5, 60], 'L' => [6, 70]]))->assertOk();
        $this->assertSame(['M' => 5.0, 'L' => 6.0], $this->stock());
        $this->deleteJson("/api/direct-purchases/$id")->assertOk();
        $this->assertSame([], $this->stock());
    }

    public function test_a_purchase_booked_before_movements_were_kept_is_taken_back_by_its_lines(): void
    {
        $id = $this->buyTheOldWay();
        DB::table('stock_transactions')->where('reference_type', 'DIRECT_PURCHASE')->where('reference_id', $id)->delete();
        $this->deleteJson("/api/direct-purchases/$id")->assertOk();
        $this->assertSame([], $this->stock());
    }

    public function test_the_purchase_order_and_the_accounts_stay_as_they_were(): void
    {
        $order = $this->postJson('/api/purchase-orders', ['supplier_id' => $this->supplier, 'status' => 'APPROVED', 'items' => [['product_id' => $this->product, 'quantity' => 12, 'unit_cost' => 60]]])->assertCreated()->json('data.id');
        DB::table('purchase_orders')->where('id', $order)->update(['status' => 'APPROVED']);
        $id = $this->postJson('/api/direct-purchases', $this->payload(['M' => [4, 60], 'L' => [6, 70]], ['purchaseOrderId' => $order]))->assertCreated()->json('data.id');
        $accounts = $this->accounts();
        $this->assertStringContainsString('660', json_encode($accounts));
        $this->assertSame(10.0, $this->received($order));
        $this->label($id);
        $this->assertSame(['M' => 4.0, 'L' => 6.0], $this->stock());
        $this->assertSame([10.0, $accounts], [$this->received($order), $this->accounts()]);
        $this->putJson("/api/direct-purchases/$id", $this->payload(['M' => [5, 60], 'L' => [6, 70]], ['purchaseOrderId' => $order]))->assertOk();
        $this->assertSame(11.0, $this->received($order));
        $this->assertStringContainsString('720', json_encode($this->accounts()));
    }

    /** Every account of the trial balance, in the order of the report. */
    private function accounts(): array
    {
        return $this->getJson('/api/accounting/trial-balance')->assertOk()->json('data');
    }

    private function received(int $order): float
    {
        return (float) DB::table('purchase_order_items')->where('purchase_order_id', $order)->value('received_qty');
    }

    public function test_a_line_without_sizes_or_design_is_labelled_under_the_variant_it_is_in_stock_as(): void
    {
        $line = ['sNo' => 1, 'productId' => $this->product, 'size' => 'M', 'qty' => 3, 'cost' => 60, 'price' => 100, 'amount' => 300, 'jumpDetails' => []];
        $id = $this->postJson('/api/direct-purchases', $this->payload(['M' => [3, 60]], ['items' => [$line]]))->assertCreated()->json('data.id');
        $this->label($id);
        $this->assertSame(['M' => 3.0], $this->stock());
        $this->getJson('/api/pos-sales/barcode-lookup?barcode='.DB::table('barcodes')->where('direct_purchase_id', $id)->value('barcode'))->assertOk()->assertJsonPath('data.stock_qty', 3);
    }

    public function test_an_inventory_entry_row_without_design_is_labelled_under_the_variant_it_is_in_stock_as(): void
    {
        $lr = $this->postJson('/api/transport-entries', ['lr_no' => 'LR-1'])->assertCreated()->json('data.id');
        $invoice = $this->postJson('/api/invoices', ['transportEntryId' => $lr, 'supplierId' => $this->supplier, 'invoiceNo' => 'B-1', 'invoiceDate' => BusinessDay::today(),
            'entryDate' => BusinessDay::today(), 'pieces' => 2, 'baseAmount' => 120, 'netAmount' => 120])->assertCreated()->json('data.id');
        $entry = $this->postJson('/api/inventory-entries', ['transportEntryId' => $lr, 'invoiceId' => $invoice, 'supplierId' => $this->supplier, 'productId' => $this->product,
            'expMargin' => '40', 'sTax' => '5', 'items' => [['size' => 'L', 'qty' => 2, 'cost' => 60, 'mrp' => 100, 'amount' => 120]]])->assertSuccessful()->json('data.id');
        $item = DB::table('inventory_entry_items')->where('inventory_entry_id', $entry)->first();
        $this->postJson('/api/barcodes/generate', ['items' => [['sourceItemId' => $item->id, 'inventoryEntryId' => $entry, 'inventoryItemId' => $item->id,
            'productId' => $this->product, 'productName' => 'Shirt', 'size' => 'L', 'designNo' => '-', 'qty' => 2, 'mrp' => 100, 'sellingPrice' => 100, 'finalPrice' => 100]]])->assertOk();
        $this->assertSame((int) $item->variant_id, (int) DB::table('barcodes')->where('inventory_item_id', $item->id)->value('variant_id'));
        $this->assertSame(['L' => 2.0], $this->stock());

        // "Update" on this row was answered as saved and saved nothing.
        $this->putJson('/api/barcodes/source-item', ['inventoryEntryId' => $entry, 'inventoryItemId' => $item->id, 'productId' => $this->product, 'size' => 'L', 'mrp' => 80, 'discountPerc' => 25])->assertOk();
        $shown = $this->getJson("/api/inventory-entries/$entry")->assertOk()->assertJsonPath('data.exp_margin', '40')->assertJsonPath('data.s_tax', '5')->json('data.items.0');
        $this->assertEquals([80, 60, 60], [$shown['mrp'], $shown['final_price'], DB::table('barcodes')->where('inventory_item_id', $item->id)->value('final_price')]);
        $this->assertEquals(60, DB::table('inventory_entry_items')->where('id', $item->id)->value('unit_price'));
    }

    public function test_an_mrp_typed_on_the_barcode_page_changes_the_price_and_never_the_cost(): void
    {
        $line = ['sNo' => 1, 'productId' => $this->product, 'size' => 'M', 'qty' => 3, 'cost' => 60, 'price' => 100, 'amount' => 300, 'jumpDetails' => []];
        $id = $this->postJson('/api/direct-purchases', $this->payload(['M' => [3, 60]], ['items' => [$line]]))->assertCreated()->json('data.id');
        $item = DB::table('direct_purchase_items')->where('direct_purchase_id', $id)->value('id');
        $row = ['directPurchaseItemId' => $item, 'productId' => $this->product, 'size' => 'M', 'designNo' => '', 'mrp' => '150', 'discountPerc' => '10'];
        $this->putJson('/api/barcodes/source-item', $row)->assertOk()->assertJsonPath('data.finalPrice', 135);
        $this->label($id);
        $this->putJson('/api/barcodes/source-item', ['mrp' => 200] + $row)->assertOk();
        $saved = DB::table('direct_purchase_items')->find($item);
        $this->assertEquals([60, 200, 600], [$saved->cost, $saved->price, $saved->amount]);
        $this->assertEquals([10], [json_decode($saved->label_details, true)['discountPerc']]);
        $label = DB::table('barcodes')->where('direct_purchase_item_id', $item)->first();
        $this->assertEquals([200, 200, 10, 180], [$label->mrp, $label->selling_price, $label->discount_perc, $label->final_price]);
        // The labelled goods are in stock as size M: another size would part the labels from their stock.
        $this->putJson('/api/barcodes/source-item', ['size' => 'L'] + $row)->assertStatus(422);

        $sizes = $this->buy();
        $item = DB::table('direct_purchase_items')->where('direct_purchase_id', $sizes)->value('id');
        $this->putJson('/api/barcodes/source-item', ['directPurchaseItemId' => $item, 'jumpDetailIndex' => 1, 'mrp' => 120, 'discountPerc' => 0])->assertOk();
        $saved = DB::table('direct_purchase_items')->find($item);
        $this->assertEquals([66, 1120], [$saved->cost, $saved->amount]);
        $this->assertEquals([100, 120], DB::table('barcodes')->where('direct_purchase_item_id', $item)->orderBy('jump_detail_index')->distinct()->pluck('final_price')->all());
    }

    public function test_the_purchase_form_and_list_get_the_tax_the_bill_and_the_entry_rules_of_a_product(): void
    {
        $tax = Tax::create(['name' => 'GST 5', 'code' => 'G5', 'rate' => 5, 'type' => 'GST', 'store_id' => $this->store, 'is_active' => true])->id;
        DB::table('products')->where('id', $this->product)->update(['purchase_tax_id' => $tax, 'selling_mode' => 'CUT', 'discount_mode_value' => 7, 'margin_min' => 10,
            'purchase_entry_attributes' => json_encode([['name' => 'Colour', 'man' => true]])]);
        $listed = collect($this->getJson('/api/products?dropdown=true&limit=100&active_only=1')->assertOk()->json('data'))->firstWhere('id', $this->product);
        $this->assertEquals(['CUT', 7, 10, true], [$listed['selling_mode'], $listed['discount_mode_value'], $listed['margin_min'], $listed['purchase_entry_attributes'][0]['man']]);
        $id = $this->postJson('/api/direct-purchases', $this->payload(['M' => [4, 60]], ['taxAmount' => 12, 'total' => 252]))->assertCreated()->json('data.id');
        $this->getJson("/api/direct-purchases/$id")->assertOk()->assertJsonPath('data.items.0.product.purchase_tax.rate', fn ($rate) => (float) $rate === 5.0);
        $row = $this->getJson('/api/direct-purchases?search=JUMP-1&field=invoice_no')->assertOk()->json('data.0');
        $this->assertEquals([240, 12, 252], [$row['bill_value'], $row['tax_amount'], $row['total']]);
        $this->assertSame('Invoice Completed', $this->getJson('/api/direct-purchases/grouped?group_by=status')->assertOk()->json('data.0.label'));
    }
}
