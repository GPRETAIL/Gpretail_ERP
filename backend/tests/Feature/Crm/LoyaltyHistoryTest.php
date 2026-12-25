<?php

namespace Tests\Feature\Crm;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Loyalty > Transaction History shows the bill the points came from. */
class LoyaltyHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_history_opens_with_bills_and_shows_their_number(): void
    {
        ['store' => $store, 'user' => $user] = PosPerformanceFixture::create(1);
        Sanctum::actingAs($user);
        $customer = Customer::create(['store_id' => $store->id, 'name' => 'TEMP Asha', 'phone' => '9000000101']);
        foreach ([1, 2] as $number) {
            $bill = DB::table('pos_sales')->insertGetId(['store_id' => $store->id, 'user_id' => $user->id, 'invoice_no' => "INV-TEMP-20261225-000$number", 'status' => 'COMPLETED', 'sale_date' => now(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('loyalty_transactions')->insert(['store_id' => $store->id, 'customer_id' => $customer->id, 'pos_sale_id' => $bill, 'type' => 'EARN', 'points' => 4, 'remaining' => 4, 'created_at' => now(), 'updated_at' => now()]);
        }

        foreach (['limit=50', 'all=true'] as $query) {
            $rows = $this->getJson("/api/loyalty/transactions?$query")->assertOk()->json('data');
            $this->assertCount(2, $rows);
            $this->assertEqualsCanonicalizing(['INV-TEMP-20261225-0001', 'INV-TEMP-20261225-0002'], array_column(array_column($rows, 'pos_sale'), 'invoice_no'));
            $this->assertArrayNotHasKey('remaining_amount', $rows[0]['pos_sale']);
        }
    }
}
