<?php

namespace Tests\Feature\Crm;

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** What is typed on the customer form is kept, shown by name in the list, and can be emptied again. */
class CustomerFormTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create(['name' => 'Customer store', 'code' => 'CUSTFORM']);
        Sanctum::actingAs(User::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test', 'password' => 'secret', 'role' => 'admin', 'store_id' => $this->store->id]));
        $this->withHeader('X-Store-Id', (string) $this->store->id);
    }

    private function entry(string $type, string $name): int
    {
        return $this->postJson('/api/configurations/'.$type, ['name' => $name])->assertCreated()->json('data.id');
    }

    public function test_every_typed_field_is_kept_and_an_emptied_one_is_emptied(): void
    {
        $id = $this->postJson('/api/customers', ['customerType' => 'Retail', 'code' => 'C-1', 'name' => 'Asha', 'mobileNo' => '9000000001',
            'otherNumber' => '9840011005', 'emailId' => 'asha@example.test', 'dateOfBirth' => '2020-03-10', 'married' => true, 'marriageDate' => '2020-03-12',
            'supportCredit' => true, 'creditDays' => '30', 'creditAmount' => '4000', 'kidsBoy' => ''])->assertCreated()->json('data.id');

        // A date box needs the bare day.
        $this->getJson("/api/customers/{$id}")->assertOk()->assertJsonPath('data.other_number', '9840011005')
            ->assertJsonPath('data.date_of_birth', '2020-03-10')->assertJsonPath('data.marriage_date', '2020-03-12')->assertJsonPath('data.credit_limit', '4000.00');

        $this->putJson("/api/customers/{$id}", ['customerType' => '', 'code' => '', 'name' => 'Asha', 'mobileNo' => '9000000001', 'otherNumber' => '',
            'emailId' => '', 'dateOfBirth' => '', 'creditDays' => '', 'creditAmount' => ''])->assertOk();
        $saved = Customer::findOrFail($id);
        $this->assertSame([null, null, null, null, '0.00'], [$saved->other_number, $saved->email, $saved->date_of_birth, $saved->credit_days, $saved->credit_limit]);
        // Always filled, and what was not sent stays.
        $this->assertSame(['C-1', 'Retail', '2020-03-12'], [$saved->code, $saved->customer_type, $saved->marriage_date->toDateString()]);

        $this->putJson("/api/customers/{$id}", ['name' => ''])->assertStatus(422);
        $this->putJson("/api/customers/{$id}", ['creditDays' => 'soon'])->assertStatus(422)->assertJsonStructure(['errors' => ['creditDays']]);
    }

    public function test_the_credit_limit_from_the_form_reaches_the_over_limit_alert(): void
    {
        $id = $this->postJson('/api/customers', ['name' => 'Over', 'supportCredit' => true, 'creditAmount' => '100'])->assertCreated()->json('data.id');
        Customer::whereKey($id)->update(['current_balance' => 250]);

        $this->getJson('/api/notifications')->assertOk();
        $this->assertSame(1, Notification::where('type', 'CUSTOMER_CREDIT_LIMIT_EXCEEDED')->count());
    }

    public function test_old_credit_amounts_move_to_the_limit_only_where_none_is_set(): void
    {
        $ids = array_map(fn (string $name) => Customer::create(['name' => $name, 'store_id' => $this->store->id])->id, ['Old', 'Both', 'None']);
        DB::table('customers')->where('id', $ids[0])->update(['credit_amount' => 4, 'credit_limit' => 0]);
        DB::table('customers')->where('id', $ids[1])->update(['credit_amount' => 4, 'credit_limit' => 9]);

        $migration = require database_path('migrations/2026_12_25_170000_add_other_number_and_merge_credit_limit_in_customers_table.php');
        $migration->up();
        $migration->up(); // a second run changes nothing

        $this->assertEquals([4, 9, 0], array_map(fn (int $id) => (float) Customer::find($id)->credit_limit, $ids));
    }

    public function test_the_list_the_export_and_group_by_show_names_and_a_typed_city_stays(): void
    {
        $city = $this->entry('city', 'Salem');
        $state = $this->entry('state', 'Tamil Nadu');
        $category = $this->entry('customer_category', 'Gold');
        $employee = Employee::create(['name' => 'Ravi', 'code' => 'E-1', 'store_id' => $this->store->id, 'master_details' => ['surname' => 'Kumar']]);
        $this->postJson('/api/customers', ['name' => 'Asha', 'code' => 'C-1', 'cityId' => (string) $city, 'stateId' => $state, 'customerCategoryId' => $category, 'approvedById' => $employee->id])->assertCreated();
        $this->postJson('/api/customers', ['name' => 'Bala', 'code' => 'C-2', 'city' => 'Erode', 'state' => 'Kerala', 'active' => false])->assertCreated();

        foreach (['/api/customers?includeInactive=true', '/api/customers?includeInactive=true&all=true&batch=1'] as $list) {
            $rows = collect($this->getJson($list)->assertOk()->json('data'))->keyBy('code');
            $this->assertSame(['Salem', 'Tamil Nadu', 'Gold', 'Ravi Kumar'], [$rows['C-1']['city_name'], $rows['C-1']['state_name'], $rows['C-1']['customer_category_name'], $rows['C-1']['approved_by_name']]);
            $this->assertSame(['Erode', 'Kerala', null], [$rows['C-2']['city_name'], $rows['C-2']['state_name'], $rows['C-2']['approved_by_name']]);
        }

        $labels = fn (string $by) => collect($this->getJson("/api/customers/grouped?includeInactive=true&group_by={$by}")->assertOk()->json('data'))->pluck('label')->sort()->values()->all();
        $this->assertSame(['Erode', 'Salem'], $labels('city'));
        $this->assertSame(['No', 'Yes'], $labels('active'));
        $this->assertSame(['(Blank)', 'Gold'], $labels('customerCategory'));
        // Opening the group lists the customers it counted.
        $this->getJson('/api/customers?includeInactive=true&column_filters='.urlencode(json_encode([['field' => 'city', 'operator' => 'equals', 'value' => (string) $city]])))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'C-1');
    }
}
