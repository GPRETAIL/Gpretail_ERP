<?php

namespace Tests\Feature\Shared;

use App\Models\Agent;
use App\Models\Customer;
use App\Models\CustomerOrder;
use App\Models\Employee;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SystemConfiguration;
use App\Models\Tax;
use App\Models\Transport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A file holds names, 31-03-2026 and "1,25,000.50"; the record must hold the same as when it is typed on the form. */
class UploadedRowsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create(['name' => 'Upload store', 'code' => 'UPLOADED-ROWS']);
        Sanctum::actingAs(User::create(['name' => 'Uploader', 'username' => 'uploader', 'email' => 'uploader@example.test', 'password' => 'secret', 'role' => 'admin']));
        $this->withHeader('X-Store-Id', (string) $this->store->id);
    }

    private function entry(string $type, string $name): int
    {
        return $this->postJson("/api/configurations/$type", ['name' => $name])->assertCreated()->json('data.id');
    }

    private function attribute(string $type, string $name): int
    {
        return $this->postJson("/api/attributes/$type", ['name' => $name])->assertCreated()->json('data.id');
    }

    private function tax(string $name, float $rate, bool $active = true): int
    {
        return Tax::create(['store_id' => $this->store->id, 'name' => $name, 'code' => 'C-'.$name, 'rate' => $rate, 'type' => 'GST', 'is_active' => $active])->id;
    }

    /** The whole file is refused, and the message names the row and the word. */
    private function assertRefused(string $path, array $rows, string $message): void
    {
        $response = $this->postJson("/api/$path/bulk", $rows)->assertUnprocessable();
        $this->assertSame($message, collect($response->json('errors'))->flatten()->first());
    }

    public function test_an_item_keeps_the_numbers_of_its_attributes_also_when_a_name_is_a_number(): void
    {
        // The record numbers and the names cross over: size "1" is not record 1.
        $medium = $this->postJson('/api/sizes', ['name' => 'M'])->assertCreated()->json('data.id');
        $size = $this->postJson('/api/sizes', ['name' => (string) $medium, 'code' => 'S-ONE'])->assertCreated()->json('data.id');
        $brand = $this->postJson('/api/brands', ['name' => '501', 'code' => 'LEV'])->assertCreated()->json('data.id');
        $colour = $this->attribute('colour', 'Maroon');
        $fit = $this->attribute('fit', 'Tapered');
        $this->postJson('/api/items/bulk', [['item_code' => 77, 'selling_name' => 501, 'size_id' => $medium, 'color_id' => 'maroon', 'fit_id' => 'Tapered', 'brand_id' => 501, 'mrp' => '1,250.50']])->assertCreated();
        $item = Product::where('code', '77')->firstOrFail();
        $this->assertSame(['501', $brand, 1250.5], [$item->name, $item->brand_id, (float) $item->mrp]);
        $this->assertSame([$size, $colour, $fit], [$item->master_details['size_id'], $item->master_details['color_id'], $item->master_details['fit_id']]);

        $this->assertRefused('items', [['selling_name' => 'Good'], ['selling_name' => 'Bad', 'color_id' => 'Marron']],
            'Excel row 3: Color: "Marron" is not in this shop. Add it first, or correct it in the file, then upload again.');
        $this->assertDatabaseMissing('products', ['name' => 'Good']);
        $this->assertDatabaseMissing('attribute_values', ['name' => 'Marron']);
    }

    public function test_a_number_is_a_record_number_when_no_name_or_code_equals_it(): void
    {
        $city = $this->entry('city', 'Erode');
        $this->postJson('/api/suppliers/bulk', [['name' => 'Mill', 'city_id' => $city]])->assertCreated();
        $this->assertSame($city, Supplier::firstOrFail()->master_details['city_id']);
    }

    public function test_a_tax_column_is_the_percentage_first_then_the_name(): void
    {
        $five = $this->tax('GST 5', 5);
        $this->tax('Old 5', 5, false);
        $three = $this->tax('Gold', $five + 100);
        $this->postJson('/api/products/bulk', [
            ['name' => 'By rate', 'sales_tax_id' => '5%', 'purchase_tax_id' => 5],
            ['name' => 'By name', 'sales_tax_id' => 'gold'],
        ])->assertCreated();
        $this->assertDatabaseHas('products', ['name' => 'By rate', 'sales_tax_id' => $five, 'purchase_tax_id' => $five]);
        $this->assertDatabaseHas('products', ['name' => 'By name', 'sales_tax_id' => $three, 'tax_id' => $three]);

        // No tax has this rate or name: the record with that number is some other tax.
        $this->assertRefused('products', [['name' => 'Wrong', 'sales_tax_id' => $three]],
            "Excel row 2: Sales Tax: \"$three\" is not in this shop. Add it first, or correct it in the file, then upload again.");
        $this->tax('IGST 5', 5);
        $this->assertRefused('products', [['name' => 'Which', 'sales_tax_id' => 5]],
            'Excel row 2: Sales Tax: More than one tax has 5 %: "GST 5", "IGST 5". Type the name of the tax instead.');
        $this->postJson('/api/products/bulk', [['name' => 'Named', 'sales_tax_id' => 'IGST 5']])->assertCreated();
    }

    public function test_a_product_group_that_no_product_uses_yet_is_found(): void
    {
        $group = $this->attribute('productgroups', 'Ethnic Wear');
        $this->postJson('/api/products/bulk', [['name' => 'Kurta', 'product_group_id' => 'Ethnic Wear']])->assertCreated();
        $product = Product::where('name', 'Kurta')->firstOrFail();
        $this->assertSame($group, $product->master_details['product_group_attribute_id']);
        $this->assertDatabaseHas('categories', ['id' => $product->category_id, 'name' => 'Ethnic Wear']);
    }

    public function test_a_tax_rate_may_carry_the_percent_sign(): void
    {
        $this->postJson('/api/taxes/bulk', [['name' => 'GST 9', 'tax_percentage' => '9%']])->assertCreated();
        $this->assertDatabaseHas('taxes', ['name' => 'GST 9', 'rate' => 9, 'cgst_rate' => 4.5]);
        $this->assertRefused('taxes', [['name' => 'GST x', 'tax_percentage' => 'nine']], 'Excel row 2: Tax Percentage: "nine" is not a number.');
    }

    public function test_agent_transport_and_supplier_columns_take_the_words_of_the_form(): void
    {
        [$city, $state, $bank, $broker, $group] = [$this->entry('city', 'Erode'), $this->entry('state', 'Tamil Nadu'), $this->entry('bank', 'Canara'), $this->entry('agent_type', 'Broker'), $this->entry('supplier_group', 'Mills')];
        $tax = $this->tax('GST 18', 18);
        $this->postJson('/api/agents/bulk', [['name' => 'Mani', 'contact_no' => 9876500001, 'agent_type_id' => 'Broker', 'city_id' => 'erode', 'state_id' => 'Tamil Nadu', 'bank_id' => 'Canara', 'tax_id' => '18', 'commission_pct' => '2.5%']])->assertCreated();
        $agent = Agent::firstOrFail();
        $this->assertEquals([$broker, $city, $state, $bank, $tax, 2.5], [$agent->agent_type_id, $agent->city_id, $agent->state_id, $agent->bank_id, $agent->tax_id, $agent->commission_pct]);

        $this->postJson('/api/transports/bulk', [['name' => 'KPN', 'city_id' => 'Erode', 'tax_id' => 'GST 18', 'price' => '1,200']])->assertCreated();
        $transport = Transport::firstOrFail();
        $this->assertEquals([$city, $tax, 1200], [$transport->master_details['city_id'], $transport->master_details['tax_id'], $transport->master_details['price']]);

        $this->postJson('/api/suppliers/bulk', [['name' => 'Mill', 'pincode' => 638001, 'city_id' => 'Erode', 'supplier_group_id' => 'Mills', 'transport_id' => 'KPN', 'added_on' => '03/02/2025', 'limit_amount' => '1,25,000.50']])->assertCreated();
        $supplier = Supplier::firstOrFail();
        $this->assertSame('638001', $supplier->pincode);
        $this->assertEquals([$city, $group, $transport->id, '2025-02-03', 125000.5], array_map(fn ($key) => $supplier->master_details[$key], ['city_id', 'supplier_group_id', 'transport_id', 'added_on', 'limit_amount']));

        $this->entry('city', 'Erode');
        $this->assertRefused('agents', [['name' => 'Two', 'city_id' => 'Erode']],
            'Excel row 2: City: "Erode" is the name of more than one record in this shop. Type its code instead, or rename one of them.');
    }

    public function test_an_employee_file_takes_names_indian_dates_and_amounts_with_commas(): void
    {
        $department = $this->postJson('/api/hr-departments', ['name' => 'Sales', 'code' => 'D1'])->assertCreated()->json('data.id');
        // The same word in another list is not the department.
        $section = $this->postJson('/api/hr-sections', ['name' => 'Sales', 'code' => 'S1'])->assertCreated()->json('data.id');
        $city = $this->entry('city', 'Erode');
        $row = ['name' => 'Devi', 'contact_no' => 9876500011, 'department_id' => 'Sales', 'section_id' => 'sales', 'curr_city_id' => 'Erode', 'gross_pay' => '18,000', 'date_of_joining' => '03/02/2025', 'date_of_birth' => '15-01-1990'];
        $this->postJson('/api/employees/bulk', [$row])->assertCreated();
        $employee = Employee::firstOrFail();
        $this->assertSame([$department, '2025-02-03', 18000.0], [$employee->department_id, $employee->joining_date->toDateString(), (float) $employee->salary]);
        $this->assertSame([$section, $city, '1990-01-15'], [$employee->master_details['section_id'], $employee->master_details['curr_city_id'], $employee->master_details['date_of_birth']]);

        $this->assertRefused('employees', [['name' => 'Raja', 'contact_no' => '9876500012', 'date_of_joining' => '02/31/2025']], 'Excel row 2: Date Of Joining: "02/31/2025" is not a date. Type it like 31-03-2026.');
        $this->assertRefused('employees', [['name' => 'Raja', 'contact_no' => '9876500012', 'department_id' => 'Accounts']],
            'Excel row 2: Department: "Accounts" is not in this shop. Add it first, or correct it in the file, then upload again.');
    }

    public function test_configuration_extras_take_names_and_dates(): void
    {
        $location = $this->entry('location', 'Main Hall');
        $this->postJson('/api/configurations/counter/bulk', [['name' => 'Till 1', 'extra_data' => ['location_id' => 'Main Hall']]])->assertCreated();
        $this->assertSame($location, SystemConfiguration::where('key', 'counter')->firstOrFail()->extra_data['location_id']);
        $this->postJson('/api/configurations/seasons/bulk', [['name' => 'Pongal', 'extra_data' => ['date_from' => '05-01-2026']]])->assertCreated();
        $this->assertSame('2026-01-05', SystemConfiguration::where('key', 'seasons')->firstOrFail()->extra_data['date_from']);
    }

    public function test_a_customer_file_saves_every_column_of_the_sample(): void
    {
        [$city, $category] = [$this->entry('city', 'Erode'), $this->entry('customer_category', 'Wholesale')];
        $this->postJson('/api/customers/bulk', [['code' => 101, 'name' => 'Kumar', 'customer_type' => 'B2B', 'mobile_no' => '09876500002', 'other_number' => 4242226655, 'gender' => 'Male', 'date_of_birth' => '05/01/1990', 'married' => true, 'marriage_date' => '20-02-2015',
            'loyalty_card_number' => 'L1', 'supply_type' => 'Local', 'tan_pan' => 'ABCDE1234F', 'support_credit' => true, 'credit_days' => '30', 'credit_amount' => '1,25,000.50', 'pin_code' => 638001, 'city_id' => 'Erode', 'customer_category_id' => 'Wholesale', 'active' => false]])
            ->assertCreated()->assertJsonPath('created', 1);
        $customer = Customer::firstOrFail();
        $this->assertSame(['101', '09876500002', '1990-01-05', '2015-02-20', true, false, '638001', (string) $city, 125000.5, 30, true],
            [$customer->code, $customer->phone, $customer->date_of_birth->toDateString(), $customer->marriage_date->toDateString(), $customer->married, $customer->is_active, $customer->pincode, (string) $customer->city, (float) $customer->credit_limit, $customer->credit_days, $customer->support_credit]);
        $this->assertDatabaseHas('customers', ['gender' => 'Male', 'other_number' => '4242226655', 'loyalty_card_number' => 'L1', 'supply_type' => 'Local', 'tan_pan' => 'ABCDE1234F', 'customer_category_id' => $category]);
    }

    public function test_a_customer_with_a_known_mobile_number_is_left_out_and_named(): void
    {
        $rows = [['name' => 'Kumar', 'mobile_no' => '9876500002'], ['name' => 'No Phone'], ['name' => 'Kumar again', 'mobile_no' => '+91 98765 00002']];
        $this->postJson('/api/customers/bulk', $rows)->assertCreated()->assertJsonPath('created', 2)
            ->assertJsonPath('data.skipped', [['row' => 4, 'message' => 'The mobile number +91 98765 00002 is already saved for Kumar.']]);
        $this->postJson('/api/customers/bulk', [$rows[0]])->assertCreated()->assertJsonPath('created', 0)->assertJsonPath('data.skipped.0.row', 2);
        $this->assertSame(2, Customer::count());

        // Another store of the company keeps its own customers.
        $other = Store::create(['name' => 'Second', 'code' => 'UPLOADED-ROWS-2']);
        $this->withHeader('X-Store-Id', (string) $other->id)->postJson('/api/customers/bulk', [$rows[0]])->assertCreated()->assertJsonPath('created', 1);
    }

    public function test_a_customer_code_in_use_or_a_wrong_date_stops_the_file_with_its_row(): void
    {
        $this->postJson('/api/customers/bulk', [['name' => 'Kumar', 'code' => 'C1']])->assertCreated();
        $this->assertRefused('customers', [['name' => 'Good'], ['name' => 'Raja', 'code' => 'C1']],
            'Excel row 3: The code "C1" of Raja is used by another customer. Change it or leave it blank.');
        $this->assertRefused('customers', [['name' => 'Raja', 'date_of_birth' => '1990']], 'Excel row 2: Date Of Birth: "1990" is not a date. Type it like 31-03-2026.');
        $this->assertSame(1, Customer::count());
    }

    public function test_a_customer_order_file_takes_names_and_indian_dates(): void
    {
        [$city, $counter] = [$this->entry('city', 'Erode'), $this->entry('counter', 'Till 1')];
        $supplier = $this->postJson('/api/suppliers', ['name' => 'Mill', 'code' => 'SUP-1'])->assertCreated()->json('data.id');
        $employee = Employee::create(['store_id' => $this->store->id, 'code' => 'E1', 'name' => 'Ravi', 'is_active' => true])->id;
        $this->postJson('/api/customer-orders/bulk', [['customerName' => 'Asha', 'customerMobile' => 9000000105, 'orderDate' => '03/02/2026', 'deliveryDate' => '10-02-2026',
            'cityId' => 'Erode', 'counterId' => 'Till 1', 'supplierId' => 'SUP-1', 'receivedById' => 'Ravi', 'totalAmount' => '2,500.00']])->assertCreated();
        $order = CustomerOrder::firstOrFail();
        $this->assertSame(['2026-02-03', '2026-02-10', $city, $counter, $supplier, $employee],
            [substr((string) $order->getRawOriginal('order_date'), 0, 10), substr((string) $order->getRawOriginal('delivery_date'), 0, 10), $order->city_id, $order->counter_id, $order->supplier_id, $order->salesman_id]);
        $this->assertRefused('customer-orders', [['customerName' => 'Asha', 'cityId' => 'Erod']], 'Excel row 2: City: "Erod" is not in this shop. Add it first, or correct it in the file, then upload again.');
        $this->assertRefused('customer-orders', [['customerName' => 'Asha', 'orderDate' => 'soon']], 'Excel row 2: Order Date: "soon" is not a date. Type it like 31-03-2026.');
    }
}
