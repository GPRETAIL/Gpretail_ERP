<?php

namespace Tests\Feature\Masters;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

class ServiceCatalogTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($this->fixture['user']);
    }

    private function addService(array $fields = []): array
    {
        return $this->postJson('/api/services', ['name' => 'Blouse stitching', 'selling_price' => 350, 'hsn_code' => '998821', ...$fields])
            ->assertCreated()->json('data');
    }

    public function test_services_are_listed_apart_from_products_and_get_a_code(): void
    {
        $service = $this->addService();
        $this->assertSame('SRV-0001', $service['code']);
        $this->assertSame('SRV-0002', $this->addService(['name' => 'Saree fall'])['code']);
        $this->assertDatabaseHas('products', ['id' => $service['id'], 'is_service' => true, 'company_id' => $this->fixture['store']->id]);

        $this->getJson('/api/services')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.hsn_code', '998821');
        $productIds = collect($this->getJson('/api/products?all=true')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($service['id'], $productIds);
        $this->assertNotContains($service['id'], collect($this->getJson('/api/products?mode=dropdown')->json('data'))->pluck('id'));

        $this->putJson("/api/services/{$service['id']}", ['name' => 'Blouse stitching (lined)', 'selling_price' => 450])
            ->assertOk()->assertJsonPath('data.selling_price', 450)->assertJsonPath('data.code', 'SRV-0001');
        $this->postJson('/api/services', ['name' => 'Copy', 'code' => 'SRV-0001', 'selling_price' => 1])->assertUnprocessable()->assertJsonValidationErrors('code');
        // Products cannot be edited or deleted through the services screen.
        $this->deleteJson('/api/services/'.$this->fixture['items'][0]['productId'])->assertNotFound();
    }

    public function test_a_service_is_billed_and_returned_without_touching_stock(): void
    {
        $service = $this->addService();
        $item = $this->fixture['items'][0];
        $stockBefore = DB::table('stocks')->where('product_id', $item['productId'])->value('quantity');

        $sale = $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 450,
            'items' => [['productId' => $service['id'], 'qty' => 1, 'price' => 350], $item]])->assertCreated()->json('data');

        $this->assertDatabaseHas('pos_sale_items', ['pos_sale_id' => $sale['id'], 'product_id' => $service['id'], 'quantity' => 1]);
        $this->assertDatabaseMissing('stocks', ['product_id' => $service['id']]);
        $this->assertDatabaseMissing('stock_transactions', ['product_id' => $service['id']]);
        // The product on the same bill still leaves stock, with its batch link intact.
        $this->assertEquals($stockBefore - 1, DB::table('stocks')->where('product_id', $item['productId'])->value('quantity'));
        $this->assertDatabaseHas('stock_transactions', ['product_id' => $item['productId'], 'reference_type' => 'POS_SALE', 'reference_id' => $sale['id']]);

        $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $sale['id'], 'refundMode' => 'CASH',
            'items' => [['productId' => $service['id'], 'qty' => 1, 'price' => 350]]])->assertSuccessful();
        $this->assertDatabaseMissing('stocks', ['product_id' => $service['id']]);
        $this->assertDatabaseMissing('stock_transactions', ['product_id' => $service['id']]);

        // A billed service is switched off, not deleted, so old bills keep it.
        $this->deleteJson("/api/services/{$service['id']}")->assertOk();
        $this->assertFalse(Product::find($service['id'])->is_active);
        $this->getJson('/api/services')->assertJsonCount(0, 'data');
    }

    public function test_billing_lists_and_code_lookup_offer_services_as_always_in_stock(): void
    {
        $service = $this->addService();
        $row = collect($this->getJson('/api/pos-sales/stock-products?all=1')->assertOk()->json('data'))->firstWhere('productId', $service['id']);
        $this->assertNotNull($row);
        $this->assertTrue($row['isService']);
        $this->assertEquals(Product::SERVICE_STOCK, $row['qty']);
        $this->assertSame('998821', $row['hsnCode']);
        $this->assertCount(1, collect($this->getJson('/api/pos-sales/stock-products?search=stitch')->json('data'))->where('isService', true));

        $this->getJson('/api/pos-sales/barcode-lookup?barcode=SRV-0001')->assertOk()
            ->assertJsonPath('data.id', $service['id'])->assertJsonPath('data.isService', true)
            ->assertJsonPath('data.stock_qty', Product::SERVICE_STOCK);
    }
}
