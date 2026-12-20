<?php

namespace Tests\Feature\Sales;

use App\Models\CustomerPrice;
use App\Models\PosSale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

class CustomerPriceTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private int $customer;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(2);
        $store = $this->fixture['store'];
        $this->customer = DB::table('customers')->insertGetId(['store_id' => $store->id, 'name' => 'Wholesale buyer', 'code' => 'C'.random_int(10000, 99999),
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->cashier = User::create(['name' => 'Cashier', 'username' => 'price-cashier', 'email' => 'cashier@price.test', 'password' => 'secret-pass',
            'role' => 'cashier', 'store_id' => $store->id, 'counter_id' => $this->fixture['user']->counter_id, 'is_active' => true]);
        Sanctum::actingAs($this->fixture['user']);
    }

    private function product(int $index = 0): int
    {
        return (int) $this->fixture['items'][$index]['productId'];
    }

    private function save(array $prices)
    {
        return $this->putJson("/api/customers/{$this->customer}/prices", ['prices' => $prices]);
    }

    private function sale(float $price, ?int $customerId): array
    {
        return array_filter(['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => $price,
            'items' => [[...$this->fixture['items'][0], 'price' => $price]], 'customerId' => $customerId]);
    }

    public function test_saving_replaces_the_list_and_reads_back_with_the_normal_price(): void
    {
        $this->save([['product_id' => $this->product(0), 'price' => 80], ['product_id' => $this->product(1), 'price' => 90]])
            ->assertOk()->assertJsonCount(2, 'data');
        $this->assertDatabaseHas('customer_prices', ['customer_id' => $this->customer, 'product_id' => $this->product(0), 'price' => 80,
            'store_id' => $this->fixture['store']->id, 'created_by' => $this->fixture['user']->id]);

        // Sending one row keeps it (with its new price) and removes the other.
        $rows = $this->save([['product_id' => $this->product(0), 'price' => 75.5]])->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame(75.5, $rows[0]['price']);
        $this->assertEquals(100, $rows[0]['list_price']);
        $this->assertSame(1, CustomerPrice::count());

        $this->getJson("/api/customers/{$this->customer}/prices")->assertOk()->assertJsonPath('data.0.product_id', $this->product(0));
        $this->save([])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_product_twice_or_from_nowhere_is_refused(): void
    {
        $this->save([['product_id' => $this->product(0), 'price' => 80], ['product_id' => $this->product(0), 'price' => 70]])
            ->assertUnprocessable()->assertJsonValidationErrors('prices.1.product_id');
        $this->save([['product_id' => 999999, 'price' => 80]])->assertUnprocessable()->assertJsonValidationErrors('prices.0.product_id');
        $this->save([['product_id' => $this->product(0), 'price' => -1]])->assertUnprocessable();
        $this->assertSame(0, CustomerPrice::count());
    }

    public function test_the_counter_reads_special_prices_but_cannot_change_them(): void
    {
        $this->save([['product_id' => $this->product(0), 'price' => 80]])->assertOk();
        Sanctum::actingAs($this->cashier);
        $this->getJson("/api/customers/{$this->customer}/prices")->assertOk()->assertJsonCount(1, 'data');
        $this->save([])->assertForbidden();
        $this->assertSame(1, CustomerPrice::count());
    }

    public function test_selling_at_the_special_price_needs_no_discount_approval(): void
    {
        $this->save([['product_id' => $this->product(0), 'price' => 80]])->assertOk();
        $this->putJson('/api/approvals/limits', ['enabled' => true])->assertOk();

        Sanctum::actingAs($this->cashier);
        // 80 is 20% below the normal 100: above a cashier's 5% limit for anyone else ...
        $this->postJson('/api/pos-sales', $this->sale(80, null))->assertStatus(428)->assertJsonPath('code', 'APPROVAL_REQUIRED');
        // ... but it is this customer's price, so no discount at all.
        $this->postJson('/api/pos-sales', $this->sale(80, $this->customer))->assertCreated();
        // Going below the special price is a discount measured from it: 72 is 10% below 80.
        $this->postJson('/api/pos-sales', $this->sale(72, $this->customer))->assertStatus(428)->assertJsonPath('details.requested_percent', 10);
        $this->assertSame(1, PosSale::count());
    }

    public function test_a_variant_price_wins_over_the_product_price(): void
    {
        $map = collect(['5:0' => 90.0, '5:7' => 70.0]);
        $this->assertSame(70.0, CustomerPrice::lookup($map, 5, 7));
        $this->assertSame(90.0, CustomerPrice::lookup($map, 5, 8));
        $this->assertSame(90.0, CustomerPrice::lookup($map, 5, null));
        $this->assertNull(CustomerPrice::lookup($map, 6, null));
    }
}
