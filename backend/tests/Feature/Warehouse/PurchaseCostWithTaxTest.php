<?php

namespace Tests\Feature\Warehouse;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** A cost typed with the GST in it: stock keeps the cost without it, and the bill stays exactly what was typed. */
class PurchaseCostWithTaxTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_tax_is_taken_out_of_the_typed_cost_to_the_paisa(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $productId = $fixture['items'][0]['productId'];
        $taxId = $this->postJson('/api/taxes', ['tax_code' => 'GST5', 'name' => 'GST 5%', 'tax_type' => 'GST', 'taxPercentage' => 5, 'purchase_cost_includes_tax' => true])->assertCreated()->json('data.id');
        Product::whereKey($productId)->update(['tax_id' => $taxId, 'purchase_tax_id' => $taxId]);
        $supplierId = $this->postJson('/api/suppliers', ['name' => 'Mill', 'code' => 'MILL'])->assertCreated()->json('data.id');

        $payload = fn (float $entered, float $qty) => ['companyId' => $fixture['store']->id, 'supplierId' => $supplierId, 'purchaseType' => 'textile', 'invoiceNo' => 'M-1',
            'invoiceDate' => now()->toDateString(), 'taxLines' => [], 'billValue' => 0, 'billTax' => 0, 'purDiscount' => 0, 'total' => $entered * $qty,
            'items' => [['sNo' => 1, 'productId' => $productId, 'productName' => 'Item', 'qty' => $qty, 'cost' => 1, 'enteredCost' => $entered, 'price' => 150, 'amount' => 150 * $qty]]];

        $id = $this->postJson('/api/direct-purchases', $payload(105, 10))->assertCreated()->json('data.id');
        $line = fn () => DB::table('direct_purchase_items')->where('direct_purchase_id', $id)->first();
        $this->assertEqualsWithDelta([100, 105, 50], [(float) $line()->cost, (float) $line()->entered_cost, (float) $line()->tax_amount], 0.001);
        $this->assertEqualsWithDelta(100, (float) DB::table('products')->where('id', $productId)->value('cost_price'), 0.001, 'margin and stock value use the cost without tax');

        // 105.50 each: a piece costs 100.48, but the tax is that of the whole bill of 10,550.
        $this->putJson("/api/direct-purchases/$id", $payload(105.5, 100))->assertOk();
        $this->assertEqualsWithDelta([100.48, 105.5, 502.38], [(float) $line()->cost, (float) $line()->entered_cost, (float) $line()->tax_amount], 0.001);
        $this->assertTrue($this->getJson("/api/direct-purchases/$id")->assertOk()->json('data.items.0.product.purchase_tax.purchase_cost_includes_tax'));
    }
}
