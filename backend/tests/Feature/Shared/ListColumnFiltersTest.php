<?php

namespace Tests\Feature\Shared;

use App\Models\Agent;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\HrDepartment;
use App\Models\Product;
use App\Models\SizeGroup;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SystemConfiguration;
use App\Models\Tax;
use App\Models\Transport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The column filters of the list pages: the server answers each operator the way the table on screen does,
 * and Group By counts the same rows as the filtered list.
 */
class ListColumnFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create(['name' => 'Filters', 'code' => 'FLT-1', 'is_active' => true]);
        Sanctum::actingAs(User::create(['name' => 'Owner', 'username' => 'filter-owner', 'email' => 'filter-owner@example.test', 'password' => 'secret', 'role' => 'admin']));
        $this->withHeader('X-Store-Id', (string) $this->store->id);
    }

    /** @return array<string, array{0: string, 1: class-string, 2: string|null}> list, model, a column that may be empty */
    public static function lists(): array
    {
        return [
            'agents' => ['agents', Agent::class, 'email'],
            'brands' => ['brands', Brand::class, 'printing_name'], // Kept inside the master_details JSON.
            'categories' => ['categories', Category::class, 'description'],
            'customers' => ['customers', Customer::class, 'email'],
            'employees' => ['employees', Employee::class, 'phone'],
            'products' => ['products', Product::class, 'barcode'],
            'suppliers' => ['suppliers', Supplier::class, 'city'],
            'taxes' => ['taxes', Tax::class, null],
            'transports' => ['transports', Transport::class, 'phone'],
        ];
    }

    /** The table filters these lists itself, so it needs every row of the search and not one page. */
    #[DataProvider('wholeLists')]
    public function test_the_whole_list_comes_when_the_table_asks_for_it(string $list, string $model, array $kind): void
    {
        $text = $model === SystemConfiguration::class ? 'value' : 'name';
        $store = in_array($model, [Product::class, SizeGroup::class], true) ? 'company_id' : 'store_id';
        for ($i = 1; $i <= 60; $i++) { // One page holds 50 when no limit is asked for.
            $model::unguarded(fn () => $model::create($kind + [$store => $this->store->id, 'code' => "W-{$i}",
                $text => ($i > 55 ? 'Other ' : 'Match ').$i, 'is_active' => $i > 1]));
        }
        $reply = $this->getJson("/api/{$list}?all=true&batch=1&search=Match")->assertOk();
        $this->assertCount(55, $reply->json('data'));
        $this->assertNull($reply->json('next_before_id'));
        $this->assertCount(1, array_filter($reply->json('data'), fn ($row) => ! $row['is_active']), 'A switched-off record is on the list too.');
    }

    /** @return array<string, array{0: string, 1: class-string, 2: array<string, string>}> list, model, what makes a record one of the list */
    public static function wholeLists(): array
    {
        return [
            'items' => ['items', Product::class, []],
            'configurations' => ['configurations/city', SystemConfiguration::class, ['key' => 'city']],
            'counters' => ['configurations/counter', SystemConfiguration::class, ['key' => 'counter']],
            'size groups' => ['size-groups', SizeGroup::class, []],
            'hr sections' => ['hr-sections', HrDepartment::class, ['configuration_type' => 'section']],
        ];
    }

    #[DataProvider('lists')]
    public function test_every_operator_keeps_the_rows_the_table_would_keep(string $list, string $model, ?string $column): void
    {
        foreach ([['A', 'Red 50% Kurta', 'North_1'], ['B', ' BLUE Kurta ', null], ['C', '500 Shirts', '']] as [$code, $name, $value]) {
            $this->record($model, $code, $name, $column ? [$column => $value] : []);
        }
        $cases = [
            ['name', 'contains', ' KURTA ', 'AB'], ['name', 'not_contains', 'kurta', 'C'],
            ['name', 'equal', 'blue kurta', 'B'], ['name', 'not_equal', 'blue kurta', 'AC'],
            ['name', 'begins_with', 'blue', 'B'], ['name', 'ends_with', 'kurta', 'AB'],
            // % and _ are ordinary characters of the text that was typed.
            ['name', 'contains', '0%', 'A'], ['name', 'not_contains', '0%', 'BC'], ['name', 'contains', '!', ''],
            // The older names, and the exact value of a Group By group.
            ['name', 'starts', 'blue', 'B'], ['name', 'ends', 'kurta', 'AB'], ['name', 'not_equals', 'blue kurta', 'AC'],
            ['name', 'equals', '500 Shirts', 'C'], ['name', 'equals', 'Shirts', ''],
            // Nothing typed yet, a name this list does not know, a column it does not offer.
            ['name', 'not_contains', '', 'ABC'], ['name', 'sounds_like', 'kurta', 'ABC'], ['store_id', 'contains', 'x', 'ABC'],
        ];
        if ($column) {
            // A row without a value does not contain anything and equals nothing.
            array_push($cases, [$column, 'blank', '', 'BC'], [$column, 'not_blank', '', 'A'], [$column, 'contains', 'NORTH', 'A'],
                [$column, 'not_contains', 'north', 'BC'], [$column, 'not_equal', 'north_1', 'BC'], [$column, 'not_contains', 'south', 'ABC'], [$column, 'equal', 'northx1', '']);
        }

        $expected = $found = [];
        foreach ($cases as [$field, $operator, $value, $codes]) {
            $expected["$field $operator $value"] = $codes;
            $found["$field $operator $value"] = $this->codes($list, compact('field', 'operator', 'value'));
        }
        $this->assertSame($expected, $found);
    }

    public function test_filters_that_cannot_be_read_leave_the_list_as_it_is(): void
    {
        $this->record(Customer::class, 'A', 'Asha');
        foreach (['nonsense', '5', '"name"', '["name"]', '{"field":"name","operator":"equals","value":"x"}', '[{"field":["name"],"value":"x"}]', '[{"field":"name","operator":["equals"],"value":["x"]}]', ['x']] as $filters) {
            $this->assertCount(1, $this->getJson('/api/customers?'.http_build_query(['column_filters' => $filters]))->assertOk()->json('data'), json_encode($filters));
        }
    }

    public function test_group_by_counts_the_rows_of_the_filtered_list_and_a_group_opens_with_that_many(): void
    {
        foreach ([['Asha', 'Chennai'], ['Bala', 'Chennai'], ['Asha Devi', 'Madurai'], ['Chitra', null], ['Deepa', ''], ['Asha Rani', '']] as $i => [$name, $city]) {
            $this->record(Customer::class, 'C'.$i, $name, ['city' => $city]);
        }
        $filter = ['field' => 'name', 'operator' => 'not_contains', 'value' => 'asha'];
        $summary = $this->getJson('/api/customers/grouped?'.http_build_query(['group_by' => 'city', 'column_filters' => json_encode([$filter])]))->assertOk()->json();

        // Without a city, whether it was never given or was emptied, is one group.
        $this->assertEqualsCanonicalizing([['Chennai', 1], ['(Blank)', 2]], array_map(fn ($group) => [$group['label'], $group['row_count']], $summary['data']));
        $this->assertSame('C1C3C4', $this->codes('customers', $filter));
        $this->assertSame(3, $summary['meta']['total_matching_rows']);
        $this->assertSame('C1', $this->codes('customers', $filter, ['field' => 'city', 'operator' => 'equals', 'value' => 'Chennai']));
        $this->assertSame('C3C4', $this->codes('customers', $filter, ['field' => 'city', 'operator' => 'blank', 'value' => '']));
    }

    public function test_a_group_opens_with_its_own_rows_when_the_page_names_the_column_differently(): void
    {
        $this->record(Product::class, 'A', 'Kurta', ['hsn_code' => '6109']);
        $this->record(Product::class, 'B', 'Saree', ['hsn_code' => '5007']);

        // The products page calls it "hsn"; config/pagination.php says which column that is.
        $this->assertSame('A', $this->codes('products', ['field' => 'hsn', 'operator' => 'equals', 'value' => '6109']));
    }

    private function record(string $model, string $code, string $name, array $more = []): void
    {
        $record = (new $model)->forceFill(['code' => $code, 'name' => $name, 'is_active' => true, ($model === Product::class ? 'company_id' : 'store_id') => $this->store->id]);
        if (array_key_exists('printing_name', $more)) {
            $more = ['master_details' => $more];
        }
        $record->forceFill($more)->save();
    }

    /** The codes of the rows a list answers for these filters, in order of code. */
    private function codes(string $list, array ...$filters): string
    {
        $rows = $this->getJson('/api/'.$list.'?'.http_build_query(['limit' => 50, 'column_filters' => json_encode($filters)]))->assertOk()->json('data');

        return collect($rows)->pluck('code')->sort()->implode('');
    }
}
