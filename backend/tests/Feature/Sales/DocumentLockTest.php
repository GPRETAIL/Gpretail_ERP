<?php

namespace Tests\Feature\Sales;

use App\Http\Controllers\Api\V1\Sales\DealerInvoiceController;
use App\Http\Controllers\Api\V1\Sales\PosSaleController;
use App\Http\Controllers\Api\V1\Warehouse\DirectPurchaseController;
use App\Http\Controllers\Api\V1\Warehouse\InventoryEntryController;
use App\Http\Controllers\Api\V1\Warehouse\PurchaseInvoiceController;
use App\Http\Controllers\Api\V1\Warehouse\PurchaseReturnController;
use App\Models\Barcode;
use App\Models\DirectPurchase;
use App\Services\Inventory\DirectPurchaseStock;
use App\Services\Pos\PosReturnWriter;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/**
 * Two cancels or returns of one document that overlap: only one may count. The other request runs at the moment this
 * one opens its transaction, so a check made before that would still say "allowed". Being refused rolls back the
 * whole transaction here, the other request's work too, so stock is read right after the other request.
 */
class DocumentLockTest extends TestCase
{
    use RefreshDatabase;

    private array $item;

    private int $store;

    private float $stockAfterOther = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(1);
        $this->store = (int) $fixture['store']->id;
        $this->item = $fixture['items'][0];
        Sanctum::actingAs($fixture['user']);
    }

    private function overlap(callable $other): void
    {
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done, $other) {
            if (! $done) {
                $done = true;
                $other();
                $this->stockAfterOther = $this->stock();
            }
        });
    }

    private function stock(): float
    {
        return (float) DB::table('stocks')->where('product_id', $this->item['productId'])->sum('quantity');
    }

    private function sell(int $quantity, array $more = []): int
    {
        return $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 100 * $quantity + 1000,
            'items' => [[...$this->item, 'qty' => $quantity], ...$more]])->assertCreated()->json('data.id');
    }

    private function returned(int $sale, int $quantity): array
    {
        return ['sourcePosSaleId' => $sale, 'items' => [['productId' => $this->item['productId'], 'variantId' => $this->item['variantId'], 'qty' => $quantity, 'price' => 100]]];
    }

    private function dealerInvoice(int $quantity): array
    {
        $customer = $this->postJson('/api/customers', ['name' => 'Dealer', 'mobileNo' => '9000000001'])->assertCreated()->json('data.id');
        $body = ['customerId' => $customer, 'items' => [['productId' => $this->item['productId'], 'variantId' => $this->item['variantId'], 'qty' => $quantity, 'price' => 100]]];

        return [$this->postJson('/api/dealer-invoices', $body)->assertCreated()->json('data.id'), $body];
    }

    public function test_a_bill_is_cancelled_once(): void
    {
        $sale = $this->sell(4);
        $this->overlap(fn () => app(PosSaleController::class)->destroy($sale));
        $this->deleteJson("/api/pos-sales/$sale")->assertNotFound()->assertJsonPath('message', 'This bill was not found. It may be cancelled already.');
        $this->assertSame(1000.0, $this->stockAfterOther);
    }

    public function test_a_piece_is_refunded_once(): void
    {
        $sale = $this->sell(1);
        $this->overlap(fn () => app(PosReturnWriter::class)->write(request(), $this->store, $this->returned($sale, 1)));
        $this->postJson('/api/pos-returns', $this->returned($sale, 1))->assertUnprocessable()
            ->assertJsonPath('message', 'Cannot return 1 of this item: only 0 can still be returned from this bill.');
        $this->assertSame(1000.0, $this->stockAfterOther);
    }

    public function test_a_bill_cancelled_during_its_return_is_not_refunded_and_the_other_way_round(): void
    {
        $sale = $this->sell(2);
        $this->overlap(fn () => app(PosSaleController::class)->destroy($sale));
        $this->postJson('/api/pos-returns', $this->returned($sale, 2))->assertUnprocessable()->assertJsonPath('message', 'This bill was not found. It may be cancelled already.');
        $this->assertSame(0, DB::table('pos_returns')->count());

        $before = $this->stock();
        $sale = $this->sell(2);
        $this->overlap(fn () => app(PosReturnWriter::class)->write(request(), $this->store, $this->returned($sale, 1)));
        $this->deleteJson("/api/pos-sales/$sale")->assertUnprocessable();
        $this->assertDatabaseHas('pos_sales', ['id' => $sale]);
        $this->assertSame($before - 1, $this->stockAfterOther);
    }

    public function test_the_same_product_on_two_return_lines_counts_together(): void
    {
        $sale = $this->sell(3);
        $line = fn (int $quantity) => $this->returned($sale, $quantity)['items'][0];
        $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $sale, 'items' => [$line(2), $line(2)]])->assertUnprocessable();
        $this->assertSame(0, DB::table('pos_returns')->count());

        $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $sale, 'items' => [$line(1), $line(2)]])->assertCreated();
        $this->assertEquals(DB::table('pos_sales')->where('id', $sale)->value('grand_total'), DB::table('pos_returns')->value('total_refund'));
    }

    public function test_cancelling_a_bill_does_not_put_its_services_into_stock(): void
    {
        $service = $this->postJson('/api/services', ['name' => 'Blouse stitching', 'selling_price' => 350])->assertCreated()->json('data.id');
        $sale = $this->sell(1, [['productId' => $service, 'qty' => 1, 'price' => 350]]);
        $this->deleteJson("/api/pos-sales/$sale")->assertOk();
        $this->assertSame(1000.0, $this->stock());
        $this->assertDatabaseMissing('stocks', ['product_id' => $service]);
    }

    public function test_a_dealer_invoice_is_cancelled_once_and_returned_once(): void
    {
        [$invoice] = $this->dealerInvoice(10);
        $this->overlap(fn () => app(DealerInvoiceController::class)->destroy(request(), $invoice));
        $this->deleteJson("/api/dealer-invoices/$invoice")->assertUnprocessable()->assertJsonPath('message', 'This dealer invoice is already cancelled.');
        $this->assertSame(1000.0, $this->stockAfterOther);

        [$invoice, $body] = $this->dealerInvoice(10);
        $this->overlap(fn () => app(DealerInvoiceController::class)->destroy(request(), $invoice));
        $this->postJson('/api/dealer-invoice-returns', [...$body, 'dealerInvoiceId' => $invoice])->assertUnprocessable();
        $this->assertSame(0, DB::table('dealer_invoice_returns')->count());
    }

    public function test_warehouse_documents_are_deleted_once(): void
    {
        $supplier = $this->postJson('/api/suppliers', ['name' => 'Supplier'])->assertCreated()->json('data.id');
        $line = ['product_id' => $this->item['productId'], 'variant_id' => $this->item['variantId'], 'quantity' => 5, 'rate' => 50, 'unit_price' => 50];
        foreach (['invoices' => [PurchaseInvoiceController::class, 5.0], 'inventory-entries' => [InventoryEntryController::class, 5.0],
            'purchase-returns' => [PurchaseReturnController::class, -5.0]] as $page => [$controller, $change]) {
            $before = $this->stock();
            $id = $this->postJson("/api/$page", ['supplier_id' => $supplier, 'invoice_no' => "B-$page", 'invoice_date' => '2026-12-01', 'entry_date' => '2026-12-01',
                'return_date' => '2026-12-01', 'items' => [$line]])->assertCreated()->json('data.id');
            $this->assertSame($before + $change, $this->stock(), $page);
            $this->overlap(fn () => app($controller)->destroy($id));
            $this->deleteJson("/api/$page/$id")->assertNotFound();
            $this->assertSame($before, $this->stockAfterOther, $page);
        }
    }

    public function test_a_direct_purchase_goes_into_stock_once_and_comes_out_once(): void
    {
        $purchase = $this->postJson('/api/direct-purchases', ['companyId' => $this->store, 'purchaseType' => 'Direct', 'invoiceNo' => 'B-1', 'invoiceDate' => '2026-12-01',
            'supplierId' => $this->postJson('/api/suppliers', ['name' => 'Supplier'])->json('data.id'), 'billValue' => 500, 'total' => 500,
            'items' => [['sNo' => 1, 'productId' => $this->item['productId'], 'productName' => 'X', 'qty' => 5, 'cost' => 100, 'price' => 200, 'amount' => 500]]])
            ->assertCreated()->json('data.id');
        $line = DB::table('direct_purchase_items')->where('direct_purchase_id', $purchase)->first();
        Barcode::create(['product_id' => $line->product_id, 'variant_id' => $line->variant_id, 'barcode' => 'LABEL-1', 'product_name' => 'X',
            'direct_purchase_id' => $purchase, 'direct_purchase_item_id' => $line->id, 'is_active' => true]);

        // The barcode screen and the purchase screen save at the same moment.
        $this->overlap(fn () => app(DirectPurchaseStock::class)->applyIfReady(DirectPurchase::find($purchase)));
        $this->assertFalse(app(DirectPurchaseStock::class)->applyIfReady(DirectPurchase::find($purchase)));
        $this->assertSame(1005.0, $this->stock());

        $this->overlap(fn () => app(DirectPurchaseController::class)->destroy($purchase));
        $this->deleteJson("/api/direct-purchases/$purchase")->assertNotFound();
        $this->assertSame(1000.0, $this->stockAfterOther);
    }
}
