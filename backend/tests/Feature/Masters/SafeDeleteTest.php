<?php

namespace Tests\Feature\Masters;

use App\Models\Brand;
use App\Models\Employee;
use App\Models\HrDepartment;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreLocalNode;
use App\Models\Supplier;
use App\Models\Tax;
use App\Models\Transport;
use App\Models\User;
use App\Services\Masters\SafeDelete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Deleting a master must never take bills, stock history or payments with it. */
class SafeDeleteTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private int $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(2);
        $this->store = (int) $this->fixture['store']->id;
        Sanctum::actingAs($this->fixture['user']);
    }

    private function sell(array $fields = []): int
    {
        return $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 100,
            'items' => [$this->fixture['items'][0]], ...$fields])->assertCreated()->json('data.id');
    }

    private function assertSwitchedOff(string $url, string $table, int $id): void
    {
        $answer = $this->deleteJson($url)->assertOk()->assertJsonPath('data.switched_off', true);
        $this->assertStringContainsString('switched off instead of deleted', $answer->json('message'));
        $this->assertDatabaseHas($table, ['id' => $id, 'is_active' => false]);
        $this->assertStringContainsString('switched off already', $this->deleteJson($url)->assertOk()->json('message'));
    }

    private function assertDeleted(string $url, string $table, int $id): void
    {
        $this->deleteJson($url)->assertOk()->assertJsonPath('data.switched_off', false);
        $this->assertDatabaseMissing($table, ['id' => $id]);
    }

    public function test_a_billed_item_keeps_its_bill_lines_and_stock_history(): void
    {
        $sale = $this->sell();
        $productId = $this->fixture['items'][0]['productId'];

        $this->assertSwitchedOff("/api/items/$productId", 'products', $productId);
        $this->assertDatabaseHas('pos_sale_items', ['pos_sale_id' => $sale, 'product_id' => $productId]);
        $this->assertDatabaseHas('stock_transactions', ['product_id' => $productId]);
        // The Product page deletes the same record, by its code.
        $this->deleteJson('/api/products/'.Product::find($productId)->code)->assertOk()->assertJsonPath('data.switched_off', true);
    }

    public function test_an_item_with_stock_is_kept_and_one_without_anything_is_deleted(): void
    {
        $inStock = $this->fixture['items'][1]['productId']; // 1000 pieces, never billed.
        $this->assertSwitchedOff("/api/items/$inStock", 'products', $inStock);

        $unused = Product::create(['company_id' => $this->store, 'name' => 'Typed by mistake', 'code' => 'MISTAKE-1', 'is_active' => true]);
        $this->assertDeleted("/api/items/{$unused->id}", 'products', $unused->id);
    }

    public function test_a_supplier_with_a_payment_and_a_customer_who_owes_money_are_kept(): void
    {
        $supplier = $this->postJson('/api/suppliers', ['name' => 'Paid supplier'])->assertCreated()->json('data.id');
        DB::table('supplier_payments')->insert(['store_id' => $this->store, 'supplier_id' => $supplier, 'payment_no' => 'SP-1',
            'payment_date' => '2026-12-01', 'amount' => 500, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSwitchedOff("/api/suppliers/$supplier", 'suppliers', $supplier);
        $this->assertDatabaseHas('supplier_payments', ['supplier_id' => $supplier]);

        $customer = $this->postJson('/api/customers', ['name' => 'Owes 100', 'mobileNo' => '9000000001'])->assertCreated()->json('data.id');
        DB::table('credit_ledgers')->insert(['customer_id' => $customer, 'debit' => 100, 'credit' => 0, 'created_at' => now(), 'updated_at' => now(),
            ...$this->fillRequired('credit_ledgers', ['customer_id', 'debit', 'credit'])]);
        $this->assertSwitchedOff("/api/customers/$customer", 'customers', $customer);
        $this->assertDatabaseHas('credit_ledgers', ['customer_id' => $customer]);

        $opening = $this->postJson('/api/customers', ['name' => 'Opening bill', 'mobileNo' => '9000000002'])->assertCreated()->json('data.id');
        DB::table('opening_bills')->insert(['store_id' => $this->store, 'party_type' => 'customer', 'party_id' => $opening, 'bill_no' => 'OB-1',
            'bill_date' => '2026-04-01', 'amount' => 900, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSwitchedOff("/api/customers/$opening", 'customers', $opening);

        $unused = $this->postJson('/api/customers', ['name' => 'Unused', 'mobileNo' => '9000000003'])->assertCreated()->json('data.id');
        $this->assertDeleted("/api/customers/$unused", 'customers', $unused);
    }

    public function test_deleting_a_login_keeps_the_bills_that_person_made(): void
    {
        $cashier = User::create(['name' => 'Cashier', 'username' => 'cashier-1', 'email' => 'cashier@example.test', 'password' => 'temporary-test-only',
            'role' => 'cashier', 'store_id' => $this->store, 'counter_id' => $this->fixture['user']->counter_id, 'is_active' => true, 'web_access' => true]);
        $cashier->createToken('till');
        Sanctum::actingAs($cashier);
        $sale = $this->sell();
        Sanctum::actingAs($this->fixture['user']);

        $this->assertSwitchedOff("/api/user-access/{$cashier->id}", 'users', $cashier->id);
        $this->assertDatabaseHas('pos_sales', ['id' => $sale, 'user_id' => $cashier->id]);
        $this->assertSame(0, $cashier->tokens()->count()); // Signed out everywhere.

        $unused = User::create(['name' => 'Never used', 'username' => 'never-used', 'email' => 'never@example.test', 'password' => 'temporary-test-only',
            'role' => 'cashier', 'store_id' => $this->store, 'is_active' => true]);
        $this->assertDeleted("/api/user-access/{$unused->id}", 'users', $unused->id);
        $this->deleteJson('/api/user-access/'.$this->fixture['user']->id)->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $this->fixture['user']->id, 'is_active' => true]);
    }

    public function test_an_employee_with_a_loan_a_transport_with_an_lr_and_a_tax_on_a_product_are_kept(): void
    {
        $employee = Employee::create(['store_id' => $this->store, 'name' => 'On loan', 'code' => 'E-1', 'phone' => '9876543210', 'is_active' => true]);
        DB::table('hr_loans')->insert(['store_id' => $this->store, 'employee_id' => $employee->id, 'created_at' => now(), 'updated_at' => now(),
            ...$this->fillRequired('hr_loans')]);
        $this->assertSwitchedOff("/api/employees/{$employee->id}", 'employees', $employee->id);
        $this->assertDatabaseHas('hr_loans', ['employee_id' => $employee->id]);
        $unused = Employee::create(['store_id' => $this->store, 'name' => 'New', 'code' => 'E-2', 'phone' => '9876543211', 'is_active' => true]);
        $this->assertDeleted("/api/employees/{$unused->id}", 'employees', $unused->id);

        $transport = Transport::create(['store_id' => $this->store, 'name' => 'Lorry', 'code' => 'T-1', 'is_active' => true]);
        DB::table('transport_entries')->insert(['transport_id' => $transport->id, 'created_at' => now(), 'updated_at' => now(),
            ...$this->fillRequired('transport_entries')]);
        $this->assertSwitchedOff("/api/transports/{$transport->id}", 'transports', $transport->id);
        $this->assertDatabaseHas('transport_entries', ['transport_id' => $transport->id]);

        $tax = Tax::create(['store_id' => $this->store, 'name' => 'GST 5', 'code' => 'GST5', 'rate' => 5, 'is_active' => true]);
        Product::whereKey($this->fixture['items'][0]['productId'])->update(['tax_id' => $tax->id]);
        $this->assertSwitchedOff("/api/taxes/{$tax->id}", 'taxes', $tax->id);
    }

    public function test_a_brand_a_size_group_a_department_and_a_counter_in_use_are_kept(): void
    {
        $product = $this->fixture['items'][0]['productId'];
        $brand = Brand::forceCreate(['store_id' => $this->store, 'name' => 'Raymond', 'code' => 'RAY', 'is_active' => true]);
        Product::whereKey($product)->update(['brand_id' => $brand->id]);
        $this->assertSwitchedOff("/api/brands/{$brand->id}", 'brands', $brand->id);
        $this->assertDatabaseHas('products', ['id' => $product, 'brand_id' => $brand->id]);

        $size = $this->postJson('/api/sizes', ['name' => 'XXL', 'code' => 'XXL'])->assertSuccessful()->json('data.id');
        $group = (int) DB::table('sizes')->where('id', $size)->value('size_group_id');
        $this->assertSwitchedOff("/api/size-groups/$group", 'size_groups', $group);
        $this->assertDatabaseHas('sizes', ['id' => $size]);
        $this->assertDeleted("/api/sizes/$size", 'sizes', $size);

        $department = HrDepartment::forceCreate(['store_id' => $this->store, 'name' => 'Sales', 'code' => 'SALES', 'configuration_type' => 'department', 'is_active' => true]);
        Employee::create(['store_id' => $this->store, 'name' => 'Seller', 'code' => 'E-9', 'phone' => '9876543219', 'department_id' => $department->id, 'is_active' => true]);
        $this->assertSwitchedOff("/api/hr-departments/{$department->id}", 'hr_departments', $department->id);

        $counter = (int) $this->fixture['user']->counter_id;
        $this->sell();
        $this->assertSwitchedOff("/api/configurations/counter/$counter", 'system_configurations', $counter);
        $this->deleteJson('/api/configurations/city/999999')->assertNotFound();
    }

    public function test_a_store_with_records_is_refused_with_a_reason(): void
    {
        $this->deleteJson("/api/companies/{$this->store}")->assertUnprocessable()
            ->assertJsonPath('message', 'This store has products, bills or settings, so it cannot be deleted. Switch it off instead.');
        $this->assertDatabaseHas('stores', ['id' => $this->store]);
    }

    public function test_a_store_on_two_servers_never_deletes_a_master(): void
    {
        // The other server may have bills for it that have not arrived here yet.
        config(['sync.node_role' => 'cloud']);
        $other = Store::create(['name' => 'Second store', 'code' => 'SECOND', 'is_active' => true]);
        StoreLocalNode::forceCreate(['store_id' => $this->store, 'enabled' => true, ...$this->fillRequired('store_local_nodes', ['store_id', 'enabled'])]);
        $paired = Product::create(['company_id' => $this->store, 'name' => 'Unused here', 'code' => 'PAIR-1', 'is_active' => true]);
        $single = new Product(['name' => 'Unused', 'code' => 'PAIR-2', 'is_active' => true]);
        $single->forceFill(['company_id' => $other->id])->saveQuietly();

        $this->assertTrue(app(SafeDelete::class)->delete($paired)['data']['switched_off']);
        $this->assertFalse(app(SafeDelete::class)->delete($single)['data']['switched_off']);
        config(['sync.node_role' => 'local']);
        $this->assertTrue(app(SafeDelete::class)->delete(Supplier::create(['store_id' => $this->store, 'name' => 'Unused', 'code' => 'S-9', 'is_active' => true]))['data']['switched_off']);
    }

    /** A new table that points at a master has to be put in one of the two lists, or a delete could empty it. */
    public function test_every_table_that_points_at_a_master_is_known(): void
    {
        $names = ['products' => '/(^|_)product_id$/', 'suppliers' => '/(^|_)supplier_id$/', 'customers' => '/(^|_)customer_id$/', 'employees' => '/(^|_)(employee_id|salesman_id|sales_man_id)$/',
            'transports' => '/(^|_)transport_id$/', 'taxes' => '/(^|_)tax_id$/', 'users' => null,
            'brands' => '/(^|_)brand_id$/', 'categories' => '/^category_id$/', 'sizes' => '/^size_id$/', 'size_groups' => '/^size_group_id$/', 'attribute_values' => '/^colou?r_id$/',
            'agents' => '/(^|_)agent_id$/', 'hr_departments' => '/^department_id$/', 'hr_designations' => '/^designation_id$/', 'system_configurations' => '/(^|_)(counter|city|state|location)_id$/'];
        $pointing = array_fill_keys(array_keys($names), []);
        $columns = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $columns[] = "$table.$column";
                foreach ($names as $master => $pattern) {
                    if ($pattern && preg_match($pattern, $column)) {
                        $pointing[$master][] = "$table.$column";
                    }
                }
            }
            foreach (Schema::getForeignKeys($table) as $key) {
                if (isset($pointing[$key['foreign_table']]) && strtolower($key['on_delete']) === 'cascade') {
                    $pointing[$key['foreign_table']][] = $table.'.'.$key['columns'][0];
                }
            }
        }
        foreach ($pointing as $master => $places) {
            $known = [...SafeDelete::USED_IN[$master], ...SafeDelete::GOES_WITH[$master] ?? []];
            $this->assertSame([], array_values(array_diff(array_unique($places), $known)), "Not in SafeDelete for $master");
        }
        $listed = array_merge(...array_values(SafeDelete::USED_IN), ...array_values(SafeDelete::GOES_WITH));
        $this->assertSame([], array_values(array_diff($listed, $columns)), 'SafeDelete names a column that does not exist');
    }

    /** A value for every column the table insists on, so the test does not break when a table gets a new one. */
    private function fillRequired(string $table, array $skip = ['store_id', 'employee_id', 'transport_id']): array
    {
        $row = [];
        foreach (Schema::getColumns($table) as $column) {
            if ($column['nullable'] || $column['default'] !== null || $column['auto_increment'] || in_array($column['name'], $skip, true)) {
                continue;
            }
            $row[$column['name']] = match (true) {
                str_contains($column['type'], 'date') => '2026-12-01',
                str_contains($column['type'], 'int'), str_contains($column['type'], 'numeric'), str_contains($column['type'], 'decimal') => 1,
                default => 'x',
            };
        }

        return $row;
    }

    public function test_an_id_and_a_code_with_the_same_number_are_not_mixed_up(): void
    {
        $first = $this->postJson('/api/items', ['name' => 'First', 'code' => 'TEMP'])->assertCreated()->json('data.id');
        $second = $this->postJson('/api/items', ['name' => 'Second', 'code' => 'SECOND'])->assertCreated()->json('data.id');
        DB::table('products')->where('id', $first)->update(['code' => (string) $second]);

        $this->getJson("/api/products/$second")->assertOk()->assertJsonPath('data.name', 'Second');
        $this->deleteJson("/api/items/$second")->assertOk()->assertJsonPath('message', '"Second" deleted.');
        $this->assertDatabaseHas('products', ['id' => $first]);
        // With no such id left, the number is read as a code. A code that only starts with a number is never an id.
        $this->getJson("/api/products/$second")->assertOk()->assertJsonPath('data.name', 'First');
        $this->deleteJson("/api/products/{$first}UP")->assertNotFound();
    }

    public function test_pickers_leave_out_switched_off_records(): void
    {
        foreach (['Open', 'Closed'] as $name) {
            $supplier = $this->postJson('/api/suppliers', ['name' => $name])->assertCreated()->json('data.id');
            $product = $this->postJson('/api/items', ['name' => $name, 'code' => $name])->assertCreated()->json('data.id');
        }
        DB::table('suppliers')->where('id', $supplier)->update(['is_active' => false]);
        DB::table('products')->where('id', $product)->update(['is_active' => false]);

        foreach (['/api/suppliers?limit=50', '/api/products?mode=dropdown&limit=50'] as $list) {
            $names = fn (string $url) => collect($this->getJson($url)->assertOk()->json('data'))->pluck('name')->intersect(['Open', 'Closed'])->sort()->values()->all();
            $this->assertSame(['Closed', 'Open'], $names($list));
            $this->assertSame(['Open'], $names($list.'&active_only=1'));
        }
    }
}
