<?php

namespace Tests\Feature\Warehouse;

use App\Models\Barcode;
use App\Models\Category;
use App\Models\InventoryEntry;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SyncOutboxEvent;
use App\Models\Tax;
use App\Models\Transport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** AI Purchase Invoice Inwarding: saving a reviewed invoice. */
class InvoiceAiPurchaseFlowTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create(['name' => 'Main Store', 'code' => 'STR-001']);
        Sanctum::actingAs(User::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.com', 'password' => 'secret123',
            'role' => 'admin', 'store_id' => $this->store->id, 'is_active' => true]));
    }

    private function save(array $overrides = [])
    {
        return $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)->postJson('/api/v1/invoice-ai/process-flow', array_replace([
            'supplier' => ['name' => 'Fresh Textiles', 'gstin' => '33AAAAA0000A1Z5', 'phone' => '9876543210', 'address' => 'Main Bazaar, Retail Street'],
            'invoice' => ['invoice_no' => 'FT-1', 'subtotal' => 100, 'tax_amount' => 5],
            'transport' => ['transport_name' => 'Fast Cargo'],
            'items' => [['description' => 'Cotton Shirt', 'is_new_product' => true, 'quantity' => 2, 'rate' => 100]],
            'generate_barcodes' => true,
            'code_type' => 'code',
        ], $overrides));
    }

    public function test_a_bill_without_a_supplier_is_not_booked_to_another_one(): void
    {
        $other = Supplier::create(['name' => 'Someone Else', 'is_active' => 1]);

        $this->save(['supplier' => ['name' => '', 'gstin' => '']])->assertStatus(422)->assertJsonPath('message', 'Enter the supplier: its name is not on this bill.');
        $this->assertSame(0, PurchaseInvoice::where('supplier_id', $other->id)->count());
    }

    public function test_a_new_supplier_product_and_transport_are_numbered_by_their_record_number(): void
    {
        $category = tap((new Category)->forceFill(['name' => 'Shirts', 'code' => 'SHIRTS', 'store_id' => $this->store->id]))->save();
        $this->save()->assertCreated();

        $supplier = Supplier::where('name', 'Fresh Textiles')->firstOrFail();
        $this->assertSame('SUP'.$supplier->id, $supplier->code);
        $product = Product::where('name', 'Cotton Shirt')->firstOrFail();
        $this->assertSame(['PRD'.$product->id, 'PRD'.$product->id], [$product->code, $product->barcode]);
        $this->assertSame($category->id, $product->category_id); // The store's own category, never a fixed id.
        $this->assertMatchesRegularExpression('/^TRP\d+$/', Transport::where('name', 'Fast Cargo')->value('code'));
        $this->assertSame('code', Barcode::where('product_id', $product->id)->value('code_type'));
        $this->assertNotSame('', (string) InventoryEntry::value('entry_no'));
        // The stickers are found for the LR (Barcode Search opened from the success screen).
        $transportEntryId = InventoryEntry::value('transport_entry_id');
        $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)->getJson('/api/barcodes?transport_entry_id='.$transportEntryId)
            ->assertOk()->assertJsonPath('data.0.product_id', $product->id);
    }

    public function test_the_lists_show_the_import_and_edit_opens_it_like_a_typed_invoice(): void
    {
        $this->withHeader('X-Company-Scope-Id', (string) $this->store->id);
        $five = Tax::create(['name' => 'GST 5%', 'rate' => 5, 'store_id' => $this->store->id]);
        $twelve = Tax::create(['name' => 'GST 12%', 'rate' => 12, 'store_id' => $this->store->id]);
        // 2 x 100 at 5% + 1 x 300 at 12% = 500 + 10 + 36 = 546, rounded by 0.
        $data = $this->save([
            'invoice' => ['invoice_no' => 'FT-9', 'invoice_date' => '2026-12-18', 'due_date' => '2027-01-17', 'subtotal' => 500, 'tax_amount' => 46, 'cgst' => 23, 'sgst' => 23, 'igst' => 0, 'grand_total' => 546],
            'transport' => ['transport_name' => 'Fast Cargo', 'lr_no' => 'LR-9', 'packages_count' => 3, 'vehicle_no' => 'TN38AB1234', 'eway_bill_no' => '181000000001'],
            'items' => [
                ['description' => 'Cotton Shirt', 'is_new_product' => true, 'quantity' => 2, 'rate' => 100, 'tax_percent' => 5, 'tax_amount' => 10, 'selling_price' => 150, 'mrp' => 180, 'new_product_data' => ['name' => 'Cotton Shirt', 'hsn_code' => '6205', 'tax_id' => $five->id]],
                ['description' => 'Silk Saree', 'is_new_product' => true, 'quantity' => 1, 'rate' => 300, 'tax_percent' => 12, 'tax_amount' => 36, 'selling_price' => 450, 'mrp' => 500, 'new_product_data' => ['name' => 'Silk Saree', 'tax_id' => $twelve->id]],
            ],
        ])->assertCreated()->assertJsonPath('data.inventory_entries_count', 2)->json('data');

        $lr = $this->getJson("/api/transport-entries/{$data['transport_entry']['id']}")->assertOk()->json('data');
        $this->assertSame(['Fresh Textiles', 'TN38AB1234', '181000000001', 3], [$lr['supplier']['name'], $lr['vehicle_no'], $lr['eway_bill_no'], $lr['no_of_bundles']]);

        $id = $data['purchase_invoice']['id'];
        $invoice = $this->getJson("/api/invoices/$id")->assertOk()->json('data');
        $this->assertSame([$lr['id'], 'LR-9', 3, 'TN38AB1234', '181000000001', '2027-01-17'], [$invoice['transport_entry_id'], $invoice['lr_no'], $invoice['bundles'], $invoice['vehicle_no'], $invoice['eway_bill_no'], $invoice['due_date']]);
        $this->assertNotEmpty($invoice['entry_date']);
        $this->assertEquals([23, 23, 0], [$invoice['cgst'], $invoice['sgst'], $invoice['igst']]);
        $this->assertEquals([[200, $five->id, 5, 210], [300, $twelve->id, 12, 336]], array_map(fn ($line) => [$line['amount_on'], $line['tax_id'], $line['tax_perc'], $line['net_amount']], $invoice['items']));

        // Invoice Entry saves what it loaded: accepted, nothing lost, no stock moved, the same total.
        $stock = DB::table('stocks')->sum('quantity');
        $this->putJson("/api/invoices/$id", ['transportEntryId' => $invoice['transport_entry_id'], 'supplierId' => $invoice['supplier_id'], 'invoiceNo' => 'FT-9', 'invoiceDate' => '2026-12-18',
            'entryDate' => $invoice['entry_date'], 'items' => array_map(fn ($line) => ['type' => $line['type'], 'amountOn' => $line['amount_on'], 'taxId' => $line['tax_id'], 'taxPerc' => $line['tax_perc'], 'netAmount' => $line['net_amount']], $invoice['items'])])->assertOk();
        $row = DB::table('purchase_invoices')->where('id', $id)->first();
        $this->assertSame('TN38AB1234', json_decode($row->master_details, true)['vehicle_no']);
        $this->assertEquals([546, 46, $stock], [$row->grand_total, $row->tax_amount, DB::table('stocks')->sum('quantity')]);
        $this->assertSame(2, DB::table('purchase_invoice_items')->where('purchase_invoice_id', $id)->count());

        // One inventory entry for each product, with the rows Inventory Entry shows; together they are the bill.
        $entries = InventoryEntry::with('items')->orderBy('id')->get();
        $this->assertEquals([210, 336], $entries->map(fn ($entry) => (float) $entry->total_amount)->all());
        $shirt = $this->getJson('/api/inventory-entries/'.$entries[0]->id)->assertOk()->json('data');
        $this->assertSame([Product::where('name', 'Cotton Shirt')->value('id'), $id, '6205', $five->id], [$shirt['product_id'], $shirt['invoice_id'], $shirt['hsn_code'], $shirt['tax_id']]);
        $this->assertEquals([200, 210, 2, 100, 150, 180, 50], [$shirt['item_value'], $shirt['total'], $shirt['items'][0]['qty'], $shirt['items'][0]['cost'], $shirt['items'][0]['selling_price'], $shirt['items'][0]['mrp'], $shirt['items'][0]['margin_perc']]);
        $this->assertSame($entries->pluck('id')->all(), Barcode::orderBy('id')->pluck('inventory_entry_id')->all());
    }

    public function test_a_new_product_keeps_the_bills_purchase_tax_beside_its_sales_tax(): void
    {
        $sales = Tax::create(['name' => 'Sales GST', 'rate' => 5, 'store_id' => $this->store->id, 'is_sales_tax' => true, 'is_purchase_tax' => false]);
        $purchase = Tax::create(['name' => 'Purchase GST', 'rate' => 5, 'store_id' => $this->store->id, 'is_sales_tax' => false, 'is_purchase_tax' => true]);
        $line = ['is_new_product' => true, 'quantity' => 1, 'rate' => 100, 'selling_price' => 150, 'mrp' => 180];
        $this->save(['items' => [
            ['description' => 'Steel Bowl', 'tax_percent' => 5, 'tax_amount' => 5, 'new_product_data' => ['name' => 'Steel Bowl', 'tax_id' => $sales->id]] + $line,
            ['description' => 'Steel Plate', 'new_product_data' => ['name' => 'Steel Plate', 'tax_id' => $sales->id]] + $line,
        ]])->assertCreated();
        $product = Product::where('name', 'Steel Bowl')->firstOrFail();
        $this->assertSame([$sales->id, $purchase->id], [$product->tax_id, $product->purchase_tax_id]);
        $this->assertNull(Product::where('name', 'Steel Plate')->firstOrFail()->purchase_tax_id);
    }

    public function test_a_supplier_keeps_the_code_it_was_given(): void
    {
        $this->assertSame('SUP-7', Supplier::create(['name' => 'Given', 'code' => 'SUP-7', 'store_id' => $this->store->id])->code);
    }

    public function test_new_prices_use_the_margin_and_the_margin_is_remembered_for_the_store(): void
    {
        $this->getJson('/api/v1/invoice-ai/margins')->assertOk()->assertJsonPath('data.selling_percent', 25)->assertJsonPath('data.mrp_percent', 35);

        $this->save(['margins' => ['selling_percent' => 40, 'mrp_percent' => 60]])->assertCreated();

        $product = Product::where('name', 'Cotton Shirt')->firstOrFail();
        $this->assertEquals([140.0, 160.0], [(float) $product->selling_price, (float) $product->mrp]);
        $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)->getJson('/api/v1/invoice-ai/margins')
            ->assertJsonPath('data.selling_percent', 40)->assertJsonPath('data.mrp_percent', 60);
    }

    public function test_an_existing_product_takes_the_invoices_new_prices(): void
    {
        $product = Product::create(['company_id' => $this->store->id, 'name' => 'Linen Shirt', 'code' => 'LINEN', 'cost_price' => 200,
            'selling_price' => 300, 'mrp' => 350, 'is_active' => true]);

        $response = $this->save(['items' => [['description' => 'Linen Shirt', 'product_id' => $product->id, 'is_new_product' => false,
            'quantity' => 1, 'rate' => 240, 'selling_price' => 340, 'mrp' => 399]]])->assertCreated();

        $product->refresh();
        $this->assertEquals([340.0, 399.0], [(float) $product->selling_price, (float) $product->mrp]);
        $response->assertJsonPath('data.prices_updated.0.product_id', $product->id);
    }

    public function test_the_same_product_on_two_lines_or_bought_again_keeps_one_barcode_at_the_new_price(): void
    {
        $line = fn (float $rate, float $price) => ['description' => 'Round Tray', 'is_new_product' => true, 'quantity' => 2, 'rate' => $rate, 'selling_price' => $price, 'mrp' => $price + 10];
        $this->save(['items' => [$line(40, 50), $line(45, 56)]])->assertCreated()->assertJsonPath('data.barcodes_count', 1)->assertJsonPath('data.total_items_processed', 2);
        $product = Product::where('name', 'Round Tray')->sole();
        $this->assertEquals([50, 50], [(float) $product->selling_price, (float) Barcode::where('product_id', $product->id)->sole()->selling_price]);

        $again = ['product_id' => $product->id, 'is_new_product' => false] + $line(48, 60);
        $entry = $this->save(['invoice' => ['invoice_no' => 'FT-2'], 'items' => [$again, ['selling_price' => 65] + $again]])->assertCreated()->json('data.inventory_entry.id');
        $label = Barcode::where('product_id', $product->id)->sole();
        $this->assertEquals([$product->barcode, 60, 60, $entry], [$label->barcode, (float) $label->selling_price, (float) $label->final_price, $label->inventory_entry_id]);
        $this->assertEquals(60, (float) $product->refresh()->selling_price);
        $this->assertEquals(8, (float) DB::table('stocks')->where('product_id', $product->id)->value('quantity'));
    }

    public function test_a_barcode_another_shop_uses_does_not_stop_the_purchase(): void
    {
        $other = Store::create(['name' => 'Another Shop', 'code' => 'STR-002']);
        $theirs = Product::create(['company_id' => $other->id, 'name' => 'Their Bowl', 'code' => 'EAN1', 'is_active' => true]);
        (new Barcode)->forceFill(['barcode' => '8901234500017', 'product_id' => $theirs->id, 'selling_price' => 5, 'is_active' => 1])->save();
        $ours = Product::create(['company_id' => $this->store->id, 'name' => 'Our Bowl', 'code' => 'OB', 'barcode' => '8901234500017', 'is_active' => true]);

        $this->save(['items' => [['description' => 'Our Bowl', 'product_id' => $ours->id, 'is_new_product' => false, 'quantity' => 1, 'rate' => 10, 'selling_price' => 15]]])->assertCreated();
        $this->assertSame(sprintf('BC%06d', $ours->id), Barcode::where('product_id', $ours->id)->sole()->barcode);
        $this->assertEquals(5, (float) Barcode::withoutGlobalScopes()->where('product_id', $theirs->id)->sole()->selling_price);
    }

    public function test_the_saved_purchase_is_queued_for_sync_but_reading_an_invoice_is_not(): void
    {
        config(['sync.node_role' => 'local']);
        $this->save()->assertCreated();

        $this->assertSame(['/v1/invoice-ai/process-flow'], SyncOutboxEvent::pluck('path')->map(fn ($path) => '/'.ltrim(preg_replace('#^/?api/#', '', $path), '/'))->all());
    }

    public function test_an_existing_product_with_sizes_needs_the_lines_size_and_its_stock_goes_to_that_size(): void
    {
        $product = Product::create(['company_id' => $this->store->id, 'name' => 'Sized Shirt', 'code' => 'SIZED', 'is_active' => true]);
        $variant = tap((new ProductVariant)->forceFill(['product_id' => $product->id, 'store_id' => $this->store->id, 'sku' => 'SIZED-M', 'barcode' => 'SIZED-M', 'design_no' => 'D-1']))->save();
        $line = ['description' => 'Sized Shirt', 'product_id' => $product->id, 'is_new_product' => false, 'quantity' => 3, 'rate' => 100];

        $this->save(['items' => [$line]])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'choose its size'));

        $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)->getJson('/api/v1/invoice-ai/product-variants/'.$product->id)
            ->assertOk()->assertJsonPath('data.0.id', $variant->id)->assertJsonPath('data.0.label', 'Design D-1 · SIZED-M');

        $this->save(['items' => [[...$line, 'variant_id' => $variant->id]]])->assertCreated();
        $this->assertEquals(3.0, (float) DB::table('stocks')->where('variant_id', $variant->id)->value('quantity'));
        $this->assertSame(['SIZED-M', $variant->id], [Barcode::sole()->barcode, Barcode::sole()->variant_id]); // Scanning it sells this size.
        $this->assertSame(0, DB::table('stocks')->where('product_id', $product->id)->whereNull('variant_id')->count());
    }
}
