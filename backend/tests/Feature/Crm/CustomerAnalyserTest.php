<?php

namespace Tests\Feature\Crm;

use App\Models\Customer;
use App\Models\PosSale;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** CRM Analyser: who is in which group, and the CRM dashboard and customer profile agreeing with it. */
class CustomerAnalyserTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private int $bill = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-23 06:00:00', 'UTC')); // 23 Dec, 11:30 IST
        $this->store = Store::create(['name' => 'Analyser store', 'code' => 'ANALYSER', 'is_active' => true]);
        $this->as('manager');
    }

    private function as(string $role): User
    {
        $user = User::firstOrCreate(['username' => "crm-$role"], ['name' => $role, 'email' => "$role@crm.test", 'password' => 'secret-pass', 'role' => $role, 'store_id' => $this->store->id, 'is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function customer(string $name, array $daysAgo = [], float $amount = 100, array $more = []): Customer
    {
        $customer = Customer::create(['store_id' => $this->store->id, 'name' => $name, 'code' => strtoupper($name), 'phone' => '98765'.str_pad((string) (Customer::count() + 1), 5, '0', STR_PAD_LEFT), ...$more]);
        foreach ($daysAgo as $days) {
            $this->sale($customer, $days, $amount);
        }

        return $customer;
    }

    private function sale(Customer $customer, int $daysAgo, float $amount = 100, string $status = 'PAID', ?Carbon $at = null): PosSale
    {
        return PosSale::create(['store_id' => $customer->store_id, 'user_id' => auth()->id(), 'customer_id' => $customer->id, 'invoice_no' => 'CRM-'.++$this->bill,
            'sale_date' => $at ?? now()->subDays($daysAgo), 'subtotal' => $amount, 'grand_total' => $amount, 'paid_amount' => $amount, 'payment_mode' => 'CASH', 'status' => $status]);
    }

    private function refund(?Customer $customer, ?PosSale $sale, float $amount, string $status = 'COMPLETED'): void
    {
        DB::table('pos_returns')->insert(['store_id' => $this->store->id, 'pos_sale_id' => $sale?->id, 'customer_id' => $customer?->id, 'return_no' => 'RR-'.++$this->bill,
            'return_date' => now(), 'total_refund' => $amount, 'refund_mode' => 'CASH', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function counts(): array
    {
        return array_filter(array_map(fn ($group) => $group['count'], $this->getJson('/api/crm/analyser')->assertOk()->json('data.groups')));
    }

    private function row(string $name): array
    {
        return collect($this->getJson('/api/crm/analyser/customers?all=true&batch=1')->assertOk()->json('data'))->firstWhere('name', $name);
    }

    public function test_every_customer_with_a_bill_is_in_exactly_one_group(): void
    {
        $this->customer('Newcomer', [29, 3]);
        $this->customer('Single', [30]);
        $this->customer('Regular', [100, 59]);
        $this->customer('Slipping', [200, 60]);
        $this->customer('Risky', [200, 90]);
        $this->customer('Gone', [400, 180]);
        $this->customer('Faithful', [90, 70, 50, 30, 10]);
        $this->customer('Best', range(5, 95, 10));
        $this->customer('Window');

        $this->assertSame(['new' => 1, 'champions' => 1, 'loyal' => 1, 'active' => 1, 'attention' => 1, 'at_risk' => 1, 'lost' => 1, 'one_bill' => 1], $this->counts());
        $this->getJson('/api/crm/analyser')->assertJsonPath('data.customers', 8)->assertJsonPath('data.without_bills', 1)->assertJsonPath('data.groups.champions.spent', 1000);
        foreach (['new' => 'Newcomer', 'one_bill' => 'Single', 'active' => 'Regular', 'attention' => 'Slipping', 'at_risk' => 'Risky', 'lost' => 'Gone', 'loyal' => 'Faithful', 'champions' => 'Best'] as $group => $name) {
            $this->getJson("/api/crm/analyser/customers?all=true&batch=1&group=$group")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', $name);
        }
        $this->assertSame(['Gone', 'Risky'], collect($this->getJson('/api/crm/analyser/customers?all=true&inactive_days=90')->json('data'))->pluck('name')->sort()->values()->all());
        $this->getJson('/api/crm/analyser/customers?group=wrong')->assertUnprocessable();
    }

    public function test_cancelled_bills_do_not_count_and_refunds_are_taken_off(): void
    {
        $buyer = $this->customer('Buyer', [80, 40], 500);
        $this->sale($buyer, 1, 9999, 'CANCELLED');
        $kept = $this->sale($buyer, 40, 300);
        $this->refund($buyer, null, 100);          // on the customer
        $this->refund(null, $kept, 50);            // only through its bill
        $this->refund($buyer, $kept, 70, 'CANCELLED');

        $row = $this->row('Buyer');
        $this->assertSame([3, 40, '2026-11-13'], [$row['bills'], $row['days_since'], $row['last_visit']]);
        $this->assertEqualsWithDelta(1150, $row['spent'], 0.001);
        $this->assertSame(40, $row['usual_gap']); // two bills on one day are one visit
        $profile = $this->getJson("/api/customers/{$buyer->id}/profile")->assertOk();
        $this->assertEqualsWithDelta(1150, $profile->json('data.highlights.lifetimeSpend'), 0.001);
        $profile->assertJsonPath('data.highlights.ordersCount', 3)->assertJsonPath('data.highlights.averageVisitGapDays', 40)->assertJsonCount(4, 'data.orderHistory');
    }

    public function test_days_are_shop_days_not_utc_days(): void
    {
        // 25 Oct 00:30 IST is still 24 Oct in UTC: 59 shop days ago, so not yet "60 days".
        $night = $this->customer('Night', [200]);
        $this->sale($night, 0, 100, 'PAID', Carbon::parse('2026-10-24 19:00:00', 'UTC'));

        $this->assertSame([59, 'Active', '2026-10-25'], [$this->row('Night')['days_since'], $this->row('Night')['group'], $this->row('Night')['last_visit']]);
    }

    public function test_a_store_sets_its_own_rules_and_the_dashboard_follows(): void
    {
        $this->customer('Twice', [100, 50], 1000);
        $this->customer('Thrice', [90, 60, 40], 100);
        $rules = ['new_days' => 15, 'attention_days' => 45, 'risk_days' => 70, 'lost_days' => 120, 'loyal_bills' => 2, 'champion_bills' => 3, 'champion_spend' => 200];
        $this->putJson('/api/crm/analyser/rules', $rules)->assertOk()->assertJsonPath('data.loyal_bills', 2);
        $this->assertSame(['champions' => 1, 'attention' => 1], $this->counts());

        $dashboard = $this->getJson('/api/crm/dashboard')->assertOk();
        $this->assertSame($this->getJson('/api/crm/analyser')->json('data.groups'), $dashboard->json('data.segmentation'));
        $dashboard->assertJsonPath('data.top_customers.0.name', 'Twice')->assertJsonPath('data.top_customers.0.orders_count', 2);

        $this->putJson('/api/crm/analyser/rules', [...$rules, 'risk_days' => 45])->assertUnprocessable()->assertJsonValidationErrors('risk_days');
        $this->putJson('/api/crm/analyser/rules', [...$rules, 'champion_bills' => 2])->assertUnprocessable()->assertJsonValidationErrors('champion_bills');
        $this->as('cashier');
        $this->putJson('/api/crm/analyser/rules', $rules)->assertForbidden();
        $this->getJson('/api/crm/analyser')->assertOk()->assertJsonPath('data.can_edit', false);
    }

    public function test_returning_customers_by_month(): void
    {
        $this->customer('One', [83, 52, 20]);  // first in October, back in November and December
        $this->customer('Two', [80, 10]);      // first in October, back in December
        $this->customer('Three', [400, 10]);   // first bought before the 12 months shown

        $months = $this->getJson('/api/crm/analyser/returning')->assertOk()->json('data');
        $this->assertCount(12, $months);
        $this->assertSame(['month' => '2026-10', 'customers' => 2, 'returned' => [1, 2]], $months[9]);
        $this->assertSame(['month' => '2026-12', 'customers' => 0, 'returned' => []], $months[11]);
        $this->assertSame(2, array_sum(array_column($months, 'customers')));
    }

    public function test_birthdays_and_anniversaries_run_over_the_year_end(): void
    {
        $this->customer('Later', [], 0, ['date_of_birth' => '1990-01-05']);
        $this->customer('Today', [], 0, ['date_of_birth' => '1985-12-23']);
        $this->customer('Pair', [], 0, ['marriage_date' => '2010-12-30']);
        $this->customer('Past', [], 0, ['date_of_birth' => '1990-12-22']);
        $this->customer('Closed', [], 0, ['date_of_birth' => '1990-12-24', 'is_active' => false]);

        $rows = $this->getJson('/api/crm/analyser/celebrations?days=30')->assertOk()->json('data');
        $this->assertSame([['Today', 'Birthday', '2026-12-23'], ['Pair', 'Anniversary', '2026-12-30'], ['Later', 'Birthday', '2027-01-05']],
            array_map(fn ($row) => [$row['name'], $row['event'], $row['date']], $rows));
        $events = $this->getJson('/api/crm/dashboard')->assertOk()->json('data');
        $this->assertSame(['Today'], array_column($events['upcoming_events'], 'name'));
        $this->assertSame(1, collect($events['action_required'])->firstWhere('key', 'celebrations_today')['count']);

        $this->travelTo(Carbon::parse('2027-02-27 06:00:00', 'UTC'));
        $this->customer('Leap', [], 0, ['date_of_birth' => '1992-02-29']);
        $this->assertSame('2027-02-28', $this->getJson('/api/crm/analyser/celebrations?days=5')->json('data.0.date'));
    }

    public function test_another_stores_customers_stay_out(): void
    {
        $other = Store::create(['name' => 'Other', 'code' => 'OTHER', 'is_active' => true]);
        $stranger = Customer::withoutGlobalScopes()->create(['store_id' => $other->id, 'name' => 'Stranger', 'code' => 'STRANGER', 'date_of_birth' => '1990-12-23']);
        $this->sale($stranger, 1);
        $this->customer('Mine', [40, 5]);

        $this->assertSame(['active' => 1], $this->counts());
        $this->getJson('/api/crm/analyser/celebrations')->assertJsonCount(0, 'data');
    }

    public function test_points_about_to_expire(): void
    {
        $customer = $this->customer('Saver');
        DB::table('loyalty_transactions')->insert(['store_id' => $this->store->id, 'customer_id' => $customer->id, 'type' => 'EARN', 'points' => 40, 'remaining' => 25, 'expires_at' => '2027-01-02', 'created_at' => now(), 'updated_at' => now()]);

        $this->getJson('/api/crm/analyser/points?days=30')->assertOk()->assertJsonPath('data.0.points', 25);
        $this->getJson('/api/loyalty/expiring?days=30')->assertOk()->assertJsonPath('data.0.name', 'Saver');
        $this->getJson('/api/crm/analyser/points?days=5')->assertJsonCount(0, 'data');
    }
}
