<?php

namespace Tests\Feature\Crm;

use App\Models\Customer;
use App\Models\CustomerOrder;
use App\Models\Employee;
use App\Models\Store;
use App\Models\SystemConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** CRM > Customer Orders: what the page sends is kept, shown on the list, and the customer picker and stock check answer for what was asked. */
class CustomerOrderTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private array $items;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(2);
        [$this->store, $this->items] = [$fixture['store'], $fixture['items']];
        Sanctum::actingAs($fixture['user']);
        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'TEMP Asha', 'phone' => '9000000101', 'address' => 'Bazaar St']);
    }

    private function line(array $extra = []): array
    {
        return ['productId' => $this->items[0]['productId'], 'productName' => 'Shirt', 'qty' => 2, 'price' => 450, ...$extra];
    }

    /** The order as the page sends it. */
    private function order(array $extra = []): array
    {
        return ['customerId' => $this->customer->id, 'orderDate' => '2026-12-25', 'deliveryDate' => '2027-01-01', 'remarks' => 'Wedding', 'items' => [$this->line()],
            'payments' => [['date' => '2026-12-25', 'amount' => 150, 'paymentMode' => 'CASH'], ['date' => '2026-12-25', 'amount' => 50, 'paymentMode' => 'UPI']], ...$extra];
    }

    public function test_the_payments_and_remarks_of_a_new_order_are_kept(): void
    {
        $id = $this->postJson('/api/customer-orders', $this->order())->assertCreated()->json('data.id');
        $this->assertDatabaseHas('customer_orders', ['id' => $id, 'net_amount' => 900, 'advance_paid' => 200, 'balance_due' => 700, 'notes' => 'Wedding']);
    }

    public function test_an_edit_recounts_the_balance_and_can_empty_a_field(): void
    {
        $counter = SystemConfiguration::create(['store_id' => $this->store->id, 'key' => 'counter', 'value' => 'TEMP Till', 'is_active' => true]);
        $id = $this->postJson('/api/customer-orders', $this->order(['counterId' => $counter->id]))->assertCreated()->json('data.id');
        $this->putJson("/api/customer-orders/$id", $this->order(['counterId' => null, 'remarks' => null, 'items' => [$this->line(['qty' => 1])],
            'payments' => [['amount' => 300, 'paymentMode' => 'CASH']]]))->assertOk();
        $this->assertDatabaseHas('customer_orders', ['id' => $id, 'net_amount' => 450, 'advance_paid' => 300, 'balance_due' => 150, 'notes' => null, 'counter_id' => null]);

        $this->putJson("/api/customer-orders/$id", ['status' => 'DELIVERED'])->assertOk();
        $this->assertDatabaseHas('customer_orders', ['id' => $id, 'status' => 'DELIVERED', 'advance_paid' => 300, 'balance_due' => 150, 'delivery_date' => '2027-01-01 00:00:00']);
    }

    public function test_the_list_carries_every_column_the_page_shows(): void
    {
        $make = fn (string $type, string $name) => SystemConfiguration::create(['store_id' => $this->store->id, 'key' => $type, 'value' => $name, 'is_active' => true])->id;
        $employee = Employee::create(['store_id' => $this->store->id, 'code' => 'TEMP-E1', 'name' => 'Ravi', 'is_active' => true]);
        $this->postJson('/api/customer-orders', $this->order(['counterId' => $make('counter', 'Till 1'), 'locationId' => $make('location', 'Ground'),
            'receivedById' => $employee->id, 'items' => [$this->line(), $this->line(['qty' => 3])]]))->assertCreated();
        $this->getJson('/api/customer-orders?limit=20')->assertOk()->assertJsonPath('data.0.customer.phone', '9000000101')->assertJsonPath('data.0.store.name', $this->store->name)
            ->assertJsonPath('data.0.counter_name', 'Till 1')->assertJsonPath('data.0.location_name', 'Ground')->assertJsonPath('data.0.salesman.name', 'Ravi')
            ->assertJsonPath('data.0.notes', 'Wedding')->assertJsonPath('data.0.total_qty', fn ($qty) => (float) $qty === 5.0);
    }

    public function test_a_typed_customer_is_found_by_number_and_never_mixed_with_somebody_else(): void
    {
        $known = $this->postJson('/api/customer-orders', $this->order(['customerId' => null, 'customerMobile' => '9000000101', 'customerName' => 'Asha K']))->assertCreated();
        $this->assertSame($this->customer->id, $known->json('data.customer_id'));

        $new = $this->postJson('/api/customer-orders', $this->order(['customerId' => null, 'customerMobile' => '9000000102', 'customerName' => 'TEMP Bala', 'customerAddress' => 'Mill Rd']))->assertCreated();
        $this->assertDatabaseHas('customers', ['id' => $new->json('data.customer_id'), 'phone' => '9000000102', 'name' => 'TEMP Bala', 'address' => 'Mill Rd', 'store_id' => $this->store->id]);

        $first = $this->postJson('/api/customer-orders', $this->order(['customerId' => null, 'customerName' => 'No Number One']))->assertCreated()->json('data.customer_id');
        $second = $this->postJson('/api/customer-orders', $this->order(['customerId' => null, 'customerName' => 'No Number Two']))->assertCreated()->json('data.customer_id');
        $this->assertNotSame($first, $second);
    }

    public function test_an_order_without_a_customer_or_a_product_is_refused(): void
    {
        $this->postJson('/api/customer-orders', $this->order(['customerId' => null]))->assertUnprocessable()
            ->assertJsonPath('errors.customerId.0', 'Choose a customer, or enter the mobile number.');
        $this->postJson('/api/customer-orders', $this->order(['items' => [['productName' => 'Shirt', 'qty' => 1, 'price' => 100]]]))->assertUnprocessable();
        $this->assertSame(0, CustomerOrder::count());
    }

    public function test_the_customer_picker_searches_what_was_typed_and_keeps_what_was_entered(): void
    {
        Customer::create(['store_id' => $this->store->id, 'name' => 'TEMP Charu', 'phone' => '9000000103', 'address' => 'Temple Rd']);
        $names = fn (string $query) => array_column($this->getJson("/api/customer-orders/customer-search?$query")->assertOk()->json('data'), 'name');
        $this->assertSame(['TEMP Charu'], $names('name=charu'));
        $this->assertSame(['TEMP Asha'], $names('contactNo=0101'));
        $this->assertSame(['TEMP Charu'], $names('area=temple'));
        $this->assertSame([], $names('name=charu&contactNo=0101'));

        $city = SystemConfiguration::create(['store_id' => $this->store->id, 'key' => 'city', 'value' => 'Erode', 'is_active' => true])->id;
        $this->postJson('/api/customer-orders/customer-quick-create', ['name' => 'TEMP Devi', 'contactNo' => '9000000104', 'area' => 'Park Rd', 'cityId' => $city])->assertCreated()
            ->assertJsonPath('data.mobile', '9000000104')->assertJsonPath('data.area', 'Park Rd')->assertJsonPath('data.cityId', $city);
        $this->assertDatabaseHas('customers', ['name' => 'TEMP Devi', 'phone' => '9000000104', 'address' => 'Park Rd', 'city' => (string) $city]);
    }

    public function test_the_stock_check_counts_the_chosen_product_only(): void
    {
        $stock = fn (string $query) => (float) $this->getJson("/api/customer-orders/stock-availability?$query")->assertOk()->json('data.availableQty');
        DB::table('stocks')->where('product_id', $this->items[1]['productId'])->update(['quantity' => 7]);
        $this->assertSame(7.0, $stock('productId='.$this->items[1]['productId']));
        $this->assertSame(0.0, $stock('productName=Nothing+like+this'));
        $this->assertSame(0.0, $stock(''));
    }

    public function test_an_uploaded_order_keeps_every_column_of_the_sample_file(): void
    {
        $counter = SystemConfiguration::create(['store_id' => $this->store->id, 'key' => 'counter', 'value' => 'TEMP Till', 'is_active' => true])->id;
        $this->postJson('/api/customer-orders/bulk', [['orderDate' => '2026-12-20', 'customerName' => 'TEMP Upload', 'customerMobile' => '9000000105', 'customerAddress' => 'Lake Rd',
            'counterId' => $counter, 'totalAmount' => '1,25,000.50', 'paidAmount' => '₹ 400', 'status' => '', 'remarks' => 'From file']])->assertCreated();
        $this->assertDatabaseHas('customer_orders', ['advance_paid' => 400, 'total_amount' => 125000.5, 'balance_due' => 124600.5, 'counter_id' => $counter, 'notes' => 'From file', 'status' => 'PENDING']);
        $this->assertDatabaseHas('customers', ['phone' => '9000000105', 'address' => 'Lake Rd']);
        $this->postJson('/api/customer-orders/bulk', [['customerName' => 'TEMP Good', 'totalAmount' => 10], ['customerName' => 'TEMP Bad', 'totalAmount' => 'ten']])
            ->assertUnprocessable()->assertJsonPath('errors.rows.0', 'Excel row 3: "ten" is not an amount. Correct it in the file and upload again.');
        $this->assertSame(1, CustomerOrder::count());
    }
}
