<?php

namespace Tests\Feature\Warehouse;

use App\Models\Barcode;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tax;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Labels: what the selling screens and Warehouse > Barcode read and save. */
class BarcodeLabelsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create(['name' => 'Silks', 'code' => 'SILKS', 'is_active' => true]);
        Sanctum::actingAs(User::create(['name' => 'Manager', 'username' => 'manager', 'email' => 'm@example.test', 'password' => 'secret123',
            'role' => 'admin', 'store_id' => $this->store->id, 'is_active' => true]));
        $this->withHeader('X-Store-Id', (string) $this->store->id);
    }

    private function product(string $code, array $values = []): Product
    {
        return Product::create(['company_id' => $this->store->id, 'name' => $code, 'code' => $code, 'is_active' => true, ...$values]);
    }

    public function test_the_selling_screens_get_the_sales_tax_of_every_label(): void
    {
        $five = Tax::create(['store_id' => $this->store->id, 'name' => 'GST 5', 'rate' => 5, 'type' => 'GST', 'is_active' => true]);
        $twelve = Tax::create(['store_id' => $this->store->id, 'name' => 'GST 12', 'rate' => 12, 'type' => 'GST', 'is_active' => true]);
        $ranged = Tax::create(['store_id' => $this->store->id, 'name' => 'Garments', 'rate' => 0, 'type' => 'RGST', 'is_active' => true, 'extra_fields' => ['rangedtable' => [
            ['from' => 0, 'to' => 2500, 'taxPercentage' => 5], ['from' => 2500.01, 'to' => 0, 'taxPercentage' => 18]]]]);
        $products = [
            'SALES' => $this->product('SALES', ['tax_id' => $twelve->id, 'purchase_tax_id' => $twelve->id, 'sales_tax_id' => $five->id]),
            'OLD' => $this->product('OLD', ['tax_id' => $twelve->id]),
            'RANGED' => $this->product('RANGED', ['tax_id' => $ranged->id, 'sales_tax_id' => $ranged->id]),
            'NONE' => $this->product('NONE'),
        ];
        foreach ($products as $code => $product) {
            Barcode::create(['product_id' => $product->id, 'barcode' => $code, 'product_name' => $code, 'mrp' => 4000, 'selling_price' => 3000, 'final_price' => 0, 'is_active' => true]);
        }

        $rates = collect($this->getJson('/api/barcodes/physical-stock?all=true&view=picker')->assertOk()->json('data'))->pluck('sales_tax_rate', 'barcode')->all();
        $this->assertEquals(['SALES' => 5, 'OLD' => 12, 'RANGED' => 18, 'NONE' => null], $rates);
        $this->assertNull($rates['NONE']);
    }
}
