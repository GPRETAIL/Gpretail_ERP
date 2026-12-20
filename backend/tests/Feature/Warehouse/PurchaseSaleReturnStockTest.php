<?php

namespace Tests\Feature\Warehouse;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** One product through a shop's day: bought, labelled, sold, returned by the customer, sent back to the supplier. Stock is checked after every step. */
class PurchaseSaleReturnStockTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private array $item;

    private int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(1);
        $this->item = $this->fixture['items'][0];
        Sanctum::actingAs($this->fixture['user']);
        $this->supplierId = $this->postJson('/api/suppliers', ['name' => 'Return Mill', 'code' => 'RET-MILL'])->assertCreated()->json('data.id');
    }

    private function stock(): float
    {
        return (float) DB::table('stocks')->where('product_id', $this->item['productId'])->sum('quantity');
    }

    /** DirectPurchaseEntry.jsx save, then BarcodeGeneration.jsx generate and Save: the goods are in stock with a barcode. */
    private function buyAndLabel(float $qty): array
    {
        $amount = $qty * 60;
        $id = $this->postJson('/api/direct-purchases', ['companyId' => $this->fixture['store']->id, 'supplierId' => $this->supplierId,
            'purchaseType' => 'Direct', 'invoiceNo' => 'RET-BILL-1', 'invoiceDate' => now()->toDateString(), 'igst' => false, 'taxLines' => [],
            'billValue' => $amount, 'otherCharges' => 0, 'billTax' => 0, 'purDiscount' => 0, 'total' => $amount,
            'items' => [['sNo' => 1, 'productId' => $this->item['productId'], 'productName' => 'TEMP Performance Item 1', 'qty' => $qty, 'cost' => 60,
                'discount' => 0, 'marginPerc' => 0, 'price' => 100, 'amount' => $amount, 'jumpDetails' => []]]])->assertCreated()->json('data.id');
        $line = $this->getJson("/api/direct-purchases/$id")->assertOk()->json('data.items.0');
        $this->postJson('/api/barcodes/generate', ['directPurchaseId' => $id, 'codeType' => 'barcode', 'items' => [[
            'sourceItemId' => $line['id'], 'directPurchaseItemId' => $line['id'], 'productId' => $line['product_id'], 'productName' => 'TEMP Performance Item 1',
            'qty' => $line['qty'], 'cost' => 60, 'marginPerc' => 0, 'sellingPrice' => 100, 'mrp' => 100, 'discountPerc' => 0, 'finalPrice' => 100,
        ]]])->assertSuccessful();
        $this->putJson("/api/direct-purchases/$id", ['invoiceWorkflowStatus' => 'invoice_progress'])->assertOk();

        return ['id' => $id, 'barcode' => DB::table('barcodes')->where('direct_purchase_id', $id)->value('barcode'),
            'entryNo' => DB::table('direct_purchases')->where('id', $id)->value('purchase_no')];
    }

    /** The Purchase Return screen's save, built the way PurchaseReturnEntry.jsx buildPayload() builds it. */
    private function returnToSupplier(array $rows, int $qtyEach = 1)
    {
        return $this->postJson('/api/purchase-returns', ['type' => 'Return-Debit Note', 'returnDate' => now()->toDateString(),
            'returnBundles' => 0, 'returnPieces' => count($rows) * $qtyEach, 'returnBoxes' => 0, 'packingPrice' => 0, 'companyId' => $rows[0]['companyId'],
            'supplierId' => $rows[0]['supplierId'], 'transportId' => null, 'taxId' => null, 'interstate' => false, 'remarks' => 'Damaged',
            'items' => array_map(fn ($row) => ['barcodeId' => $row['barcodeId'], 'inventoryItemId' => $row['inventoryItemId'], 'barcode' => $row['barcode'],
                'productName' => $row['productName'], 'designNo' => $row['designNo'], 'returnQty' => $qtyEach, 'rate' => $row['rate'],
                'discountPerc' => $row['discountPerc'], 'taxId' => null, 'taxPerc' => 0], $rows)]);
    }

    private function search(string $param, string $value): array
    {
        return $this->getJson('/api/purchase-returns/stock-search?'.http_build_query([$param => $value]))->assertOk()->json('data');
    }

    public function test_buy_sell_customer_return_and_supplier_return_keep_the_stock_right_for_piece_labels(): void
    {
        DB::table('products')->where('id', $this->item['productId'])->update(['selling_mode' => 'PIECE']);
        $start = $this->stock();
        $bought = $this->buyAndLabel(25);
        $this->assertSame($start + 25, $this->stock(), 'bought and labelled: in stock');
        $pieces = DB::table('barcodes')->where('direct_purchase_id', $bought['id'])->orderBy('id')->pluck('id')->all();
        $this->assertCount(25, $pieces, 'one label per piece');

        $saleId = $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 300,
            'items' => array_map(fn ($id) => [...$this->item, 'barcodeId' => $id, 'qty' => 1, 'price' => 100, 'discount' => 0, 'tax' => 0], array_slice($pieces, 0, 3))])
            ->assertCreated()->json('data.id');
        $this->assertSame($start + 22, $this->stock(), 'three sold');

        $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $saleId, 'items' => [['productId' => $this->item['productId'],
            'variantId' => $this->item['variantId'], 'barcodeId' => $pieces[0], 'qty' => 1, 'price' => 100]]])->assertSuccessful();
        $this->assertSame($start + 23, $this->stock(), 'one brought back by the customer');

        // The Purchase Return screen lists only pieces still on the shelf, found by supplier invoice, entry number or barcode.
        $byInvoice = $this->search('invoiceNo', 'RET-BILL-1');
        $this->assertCount(23, $byInvoice, 'the two pieces still with customers are not offered');
        $this->assertCount(23, $this->search('entryNo', $bought['entryNo']));
        $this->assertSame([], $this->search('barcode', DB::table('barcodes')->where('id', $pieces[1])->value('barcode')), 'a sold piece cannot go back');
        $row = $byInvoice[0];
        $this->assertSame(1, $row['stock']);
        $this->assertEquals(60, $row['rate'], 'returned at the purchase cost');
        $this->assertSame($this->supplierId, $row['supplierId']);
        $this->assertSame('RET-BILL-1', $row['invoiceNo']);

        $returnId = $this->returnToSupplier(array_slice($byInvoice, 0, 5))->assertCreated()->json('data.id');
        $this->assertSame($start + 18, $this->stock(), 'five sent back to the supplier');
        $saved = $this->getJson("/api/purchase-returns/$returnId")->assertOk()->json('data');
        $this->assertCount(5, $saved['items']);
        $this->assertEquals(300, $saved['total_amount']);
        $this->assertSame($this->supplierId, $saved['supplier_id']);
        $this->assertCount(18, $this->search('invoiceNo', 'RET-BILL-1'));

        $this->returnToSupplier([$byInvoice[0]])->assertStatus(422);
        $this->assertSame($start + 18, $this->stock(), 'the same piece cannot be sent back twice');
        $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 100,
            'items' => [[...$this->item, 'barcodeId' => $byInvoice[0]['barcodeId'], 'qty' => 1, 'price' => 100, 'discount' => 0, 'tax' => 0]]]);
        $this->assertFalse((bool) DB::table('barcodes')->where('id', $byInvoice[0]['barcodeId'])->value('is_active'), 'a piece sent back stays off the shelf');

        $this->deleteJson("/api/purchase-returns/$returnId")->assertOk();
        $this->assertCount(23, $this->search('invoiceNo', 'RET-BILL-1'), 'deleting the supplier return puts the pieces back on the shelf');
    }

    public function test_a_pack_label_can_go_back_up_to_the_stock_on_hand(): void
    {
        $start = $this->stock();
        $this->buyAndLabel(25);
        $rows = $this->search('barcode', DB::table('barcodes')->where('product_id', $this->item['productId'])->value('barcode'));
        $this->assertCount(1, $rows, 'pack goods share one shelf label');
        $this->assertSame((int) $start + 25, $rows[0]['stock']);

        $this->returnToSupplier($rows, 4)->assertCreated();
        $this->assertSame($start + 21, $this->stock());
        $this->returnToSupplier($rows, (int) $start + 22)->assertStatus(422);
        $this->assertSame($start + 21, $this->stock(), 'more than is on hand is refused');
    }

    public function test_a_barcode_that_is_not_in_stock_says_so(): void
    {
        $this->getJson('/api/purchase-returns/stock-search?barcode=NO-SUCH-CODE')->assertOk()
            ->assertJsonPath('data', [])->assertJsonPath('message', 'No stock found for this barcode.');
    }
}
