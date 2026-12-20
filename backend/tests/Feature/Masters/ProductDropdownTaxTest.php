<?php

namespace Tests\Feature\Masters;

use App\Models\Product;
use App\Models\Tax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

class ProductDropdownTaxTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_product_list_gives_purchase_pages_the_purchase_tax_not_the_sales_tax(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $storeId = $fixture['store']->id;
        $tcs = Tax::create(['store_id' => $storeId, 'code' => 'TCS1', 'name' => 'TCS 1%', 'type' => 'GST', 'rate' => 1, 'is_sales_tax' => true, 'is_active' => true]);
        $gst = Tax::create(['store_id' => $storeId, 'code' => 'GST5', 'name' => 'GST 5%', 'type' => 'GST', 'rate' => 5, 'is_purchase_tax' => true, 'is_active' => true]);
        Product::whereKey($fixture['items'][0]['productId'])->update(['tax_id' => $tcs->id, 'sales_tax_id' => $tcs->id, 'purchase_tax_id' => $gst->id]);

        $row = collect($this->getJson('/api/products?dropdown=true&limit=100')->assertOk()->json('data'))
            ->firstWhere('id', $fixture['items'][0]['productId']);

        $this->assertEquals(5, $row['purchaseTax']['tax_percentage']);
        $this->assertEquals(1, $row['salesTax']['tax_percentage']);
    }
}
