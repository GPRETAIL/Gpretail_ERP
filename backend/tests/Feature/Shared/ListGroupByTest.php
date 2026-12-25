<?php

namespace Tests\Feature\Shared;

use App\Models\Store;
use App\Models\User;
use App\Services\Tenancy\StoreQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Group By for any paginated list (PaginationService): group_summary=1 answers a summary from the
 * list's own query (store scope + search kept), and an expanded group's rows are filtered by its
 * column -- including lists whose controller never handled column_filters itself.
 */
class ListGroupByTest extends TestCase
{
    use RefreshDatabase;

    private function setUpStores(): array
    {
        $one = Store::create(['name' => 'Group One', 'code' => 'GRP-ONE', 'is_active' => true]);
        $two = Store::create(['name' => 'Group Two', 'code' => 'GRP-TWO', 'is_active' => true]);
        Sanctum::actingAs(User::create(['name' => 'Owner', 'username' => 'group-owner', 'email' => 'group-owner@example.test', 'password' => 'secret', 'role' => 'admin']));
        foreach ([[$one, 'A1', 'Alpha'], [$one, 'A2', 'Alpha'], [$one, 'B1', 'Beta'], [$two, 'X1', 'Alpha']] as [$store, $code, $name]) {
            $this->withHeader('X-Store-Id', (string) $store->id)
                ->postJson('/api/hr-departments', ['name' => $name, 'code' => $code])->assertCreated();
        }

        return [$one, $two];
    }

    public function test_a_list_answers_a_group_summary_from_its_own_store_scoped_query(): void
    {
        [$one] = $this->setUpStores();
        $summary = $this->withHeader('X-Store-Id', (string) $one->id)
            ->getJson('/api/hr-departments?paginate=1&group_summary=1&group_by=name&limit=20')
            ->assertOk()->assertJsonPath('success', true)->json();

        $counts = collect($summary['data'])->pluck('row_count', 'label')->all();
        $this->assertSame(['Alpha' => 2, 'Beta' => 1], $counts); // store Two's Alpha is not counted
        $this->assertSame(3, $summary['meta']['total_matching_rows']);

        $this->withHeader('X-Store-Id', (string) $one->id)
            ->getJson('/api/hr-departments?paginate=1&group_summary=1&group_by=description')
            ->assertStatus(422);
    }

    public function test_an_expanded_group_lists_only_its_own_rows(): void
    {
        [$one] = $this->setUpStores();
        $filters = json_encode([['field' => 'name', 'operator' => 'equals', 'value' => 'Alpha']]);
        $rows = $this->withHeader('X-Store-Id', (string) $one->id)
            ->getJson('/api/hr-departments?paginate=1&page=1&limit=50&column_filters='.urlencode($filters))
            ->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['A1', 'A2'], collect($rows)->pluck('code')->all());

        // Only the resource's groupable columns are accepted -- anything else is ignored.
        $other = json_encode([['field' => 'store_id', 'operator' => 'equals', 'value' => '999999']]);
        $all = $this->withHeader('X-Store-Id', (string) $one->id)
            ->getJson('/api/hr-departments?paginate=1&page=1&limit=50&column_filters='.urlencode($other))
            ->assertOk()->json('data');
        $this->assertCount(3, $all);
    }

    public function test_a_joined_group_label_does_not_clash_with_the_lists_own_search(): void
    {
        [$one, $two] = $this->setUpStores();
        User::create(['name' => 'Kavi One', 'username' => 'kavi-one', 'email' => 'kavi1@example.test', 'password' => 'secret', 'role' => 'cashier', 'store_id' => $one->id]);
        User::create(['name' => 'Kavi Two', 'username' => 'kavi-two', 'email' => 'kavi2@example.test', 'password' => 'secret', 'role' => 'cashier', 'store_id' => $two->id]);

        $summary = $this->getJson('/api/user-access?group_summary=1&group_by=company&search=Kavi')
            ->assertOk()->assertJsonPath('success', true)->json('data');
        $labels = collect($summary)->pluck('row_count', 'label')->all();
        $this->assertSame(1, $labels['Group One'] ?? null);
        $this->assertSame(1, $labels['Group Two'] ?? null);
    }

    /** A customer's city is free text: typing another store's record number must not show what that record says. */
    public function test_a_joined_label_is_never_another_stores_record(): void
    {
        [$one, $two] = $this->setUpStores();
        $city = fn (Store $store, string $name) => DB::table('system_configurations')->insertGetId(['store_id' => $store->id, 'key' => 'city', 'value' => $name, 'is_active' => true]);
        [$own, $other] = [$city($one, 'Erode'), $city($two, 'Secret of store two')];
        foreach ([$own, $other] as $id) {
            DB::table('customers')->insert(['store_id' => $one->id, 'code' => "C$id", 'name' => "Customer $id", 'city' => (string) $id]);
        }

        $labels = collect($this->withHeader('X-Store-Id', (string) $one->id)->getJson('/api/customers/grouped?group_by=city')->assertOk()->json('data'))->pluck('label', 'group_value')->all();
        $this->assertEquals([$own => 'Erode', $other => (string) $other], $labels);
    }

    /** An owner's login belongs to no store, and still has a name in the group of the bills they made. */
    public function test_a_login_without_a_store_keeps_its_name(): void
    {
        [$one] = $this->setUpStores();
        DB::table('pos_sales')->insert(['store_id' => $one->id, 'user_id' => User::where('username', 'group-owner')->value('id'), 'invoice_no' => 'G-1', 'sale_date' => now()]);

        $this->withHeader('X-Store-Id', (string) $one->id)->getJson('/api/pos-sales/grouped?group_by=user_name')
            ->assertOk()->assertJsonPath('data.0.label', 'Owner');
    }

    /** Every table a label comes from can be read inside one store. */
    public function test_every_joined_label_table_reads_inside_a_store(): void
    {
        [$one] = $this->setUpStores();
        request()->attributes->set('store_context_ids', [$one->id]);
        $seen = [];
        foreach (config('pagination.resources') as $resource) {
            foreach ($resource['groupable_columns'] ?? [] as $group) {
                if ($join = $group['join'] ?? null) {
                    StoreQuery::table($join['table'])->whereIn($join['local'], [1])->pluck(last(explode('.', $group['label_from'])), $join['local']);
                    $seen[$join['table']] = true;
                }
            }
        }
        request()->attributes->remove('store_context_ids');
        $this->assertGreaterThan(8, count($seen));
    }
}
