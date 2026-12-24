<?php

namespace Tests\Feature\Sales;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stock;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

class PosReturnRefundAmountTest extends TestCase
{
    use RefreshDatabase;

    public function test_bill_return_refunds_the_discounted_taxed_amount_paid_per_unit(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $item = $fixture['items'][0];
        // 3 × ₹100 less ₹30 discount = ₹270, plus 5% tax = ₹283.50 paid.
        $saleId = $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 283.5,
            'items' => [[...$item, 'qty' => 3, 'discount' => 30, 'tax' => 5]]])->assertCreated()->assertJsonPath('data.grand_total', '283.50')->json('data.id');

        // The client's price and discount are ignored for a bill return; the bill line decides.
        $line = ['productId' => $item['productId'], 'variantId' => $item['variantId'], 'qty' => 1, 'price' => 100, 'discount' => 30, 'tax' => 0];
        $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $saleId, 'items' => [$line]])->assertSuccessful()
            ->assertJsonPath('data.total_refund', '94.50')
            ->assertJsonPath('data.items.0.discount', '10.00')->assertJsonPath('data.items.0.tax_amount', '4.50')->assertJsonPath('data.items.0.subtotal', '94.50');
        $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $saleId, 'items' => [[...$line, 'qty' => 2]]])->assertSuccessful()
            ->assertJsonPath('data.total_refund', '189.00');
        $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $saleId, 'items' => [$line]])->assertUnprocessable();
    }

    public function test_returned_and_exchanged_bills_are_listed_with_what_is_still_to_pay(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $item = $fixture['items'][0];
        $sell = fn (array $extra) => $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'items' => [[...$item, 'qty' => 1]], ...$extra])->assertCreated()->json('data');
        $return = fn (int $saleId) => $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $saleId,
            'items' => [['productId' => $item['productId'], 'variantId' => $item['variantId'], 'qty' => 1, 'price' => 100]]])->assertSuccessful()->json('data.id');
        $first = $sell(['saleSaveAs' => 'paid_settled', 'cashAmount' => 100]);
        $exchange = $sell(['saleSaveAs' => 'paid_settled', 'appliedPosReturnId' => $return($first['id']), 'cashAmount' => 0]);
        $return($exchange['id']);

        $this->getJson('/api/pos-returns')->assertOk()->assertJsonCount(2, 'data');
        $bills = collect($this->getJson('/api/sales-reports')->assertOk()->json('data'))->keyBy('id');
        $this->assertEquals([0, 0], [$bills[$first['id']]['remaining_amount'], $bills[$exchange['id']]['remaining_amount']]);
    }

    public function test_return_without_bill_refunds_catalogue_price_plus_tax(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $this->postJson('/api/pos-returns', ['standalone' => true, 'items' => [['productId' => $fixture['items'][0]['productId'], 'qty' => 2, 'price' => 100, 'tax' => 5]]])
            ->assertSuccessful()->assertJsonPath('data.total_refund', '210.00');
    }

    public function test_a_variants_own_code_is_found_sold_and_returned_to_that_variant(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $productId = $fixture['items'][0]['productId'];
        $variant = ProductVariant::create(['product_id' => $productId, 'sku' => 'VAR-4-8B0B047C', 'barcode' => 'VAR-4-8B0B047C', 'cost_price' => 0, 'selling_price' => 0, 'mrp' => 0]);
        $variant->forceFill(['store_id' => $fixture['store']->id])->saveQuietly();
        Stock::create(['store_id' => $fixture['store']->id, 'product_id' => $productId, 'variant_id' => $variant->id, 'quantity' => 5, 'available_quantity' => 5]);

        $this->getJson('/api/pos-sales/barcode-lookup?barcode=VAR-4-8B0B047C')->assertOk()
            ->assertJsonPath('data.id', $productId)->assertJsonPath('data.variantId', $variant->id)->assertJsonPath('data.stock_qty', 5);
        $line = $this->getJson('/api/pos-returns/return-product-barcode?barcode=VAR-4-8B0B047C')->assertOk()
            ->assertJsonPath('data.items.0.variantId', $variant->id)->assertJsonPath('data.items.0.barcode', 'VAR-4-8B0B047C')
            ->assertJsonPath('data.items.0.price', 100)->assertJsonPath('data.items.0.singlePiece', false)->json('data.items.0');
        $this->postJson('/api/pos-returns', ['standalone' => true, 'items' => [$line]])->assertSuccessful()->assertJsonPath('data.total_refund', '100.00');
        $this->assertEquals(6, Stock::where('variant_id', $variant->id)->value('quantity'));

        // The fixture's label is shared by a PACK item; the same label on a PIECE item stands for one piece.
        $scan = '/api/pos-returns/return-product-barcode?barcode=TEMP-PERF-0001';
        $this->getJson($scan)->assertJsonPath('data.items.0.singlePiece', false);
        Product::withoutGlobalScopes()->whereKey($productId)->update(['selling_mode' => 'PIECE']);
        $this->getJson($scan)->assertJsonPath('data.items.0.singlePiece', true);
    }

    public function test_another_stores_variant_code_and_an_empty_scan_are_not_found(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        $other = Store::create(['name' => 'Other', 'code' => 'OTHER', 'is_active' => true]);
        $product = Product::create(['name' => 'Elsewhere', 'code' => 'ELSE', 'selling_price' => 10, 'mrp' => 10, 'is_active' => true]);
        $product->forceFill(['company_id' => $other->id])->saveQuietly();
        ProductVariant::create(['product_id' => $product->id, 'sku' => 'VAR-9-1', 'barcode' => 'VAR-9-1', 'cost_price' => 0, 'selling_price' => 0, 'mrp' => 0])
            ->forceFill(['store_id' => $other->id])->saveQuietly();
        Sanctum::actingAs($fixture['user']);
        $this->getJson('/api/pos-returns/return-product-barcode?barcode=VAR-9-1')->assertNotFound();
        $this->getJson('/api/pos-sales/barcode-lookup?barcode=VAR-9-1')->assertNotFound();
        $this->getJson('/api/pos-returns/return-product-barcode?barcode=')->assertNotFound();
    }
}
