<?php

namespace Tests\Feature\Sales;

use App\Models\Customer;
use App\Models\PosSaleItem;
use App\Models\Product;
use App\Models\Store;
use App\Models\SystemConfiguration;
use App\Models\Tax;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** What the billing screens send is kept on the bill, and what their lists and receipts read is sent back. */
class PosBillFieldsTest extends TestCase
{
    use RefreshDatabase;

    private array $items;

    private int $store;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(2);
        $this->items = $fixture['items'];
        $this->store = $fixture['store']->id;
        Sanctum::actingAs($this->user = $fixture['user']);
    }

    private function sell(array $items, array $extra = [])
    {
        return $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 1000, 'items' => $items, ...$extra]);
    }

    private function taxed(int $rate): void
    {
        $tax = Tax::create(['store_id' => $this->store, 'name' => "GST $rate%", 'code' => "GST$rate", 'rate' => $rate, 'type' => 'GST', 'is_active' => true]);
        Product::withoutGlobalScopes()->whereKey($this->items[0]['productId'])->update(['sales_tax_id' => $tax->id]);
    }

    public function test_a_line_sent_without_a_gst_rate_is_charged_the_products_own_and_a_rate_that_is_sent_stays(): void
    {
        $this->taxed(18);
        $this->sell([$this->items[0]])->assertCreated()->assertJsonPath('data.grand_total', '118.00')->assertJsonPath('data.items.0.tax_rate', '18.00')->assertJsonPath('data.items.0.tax_name', 'GST 18%');
        $this->sell([[...$this->items[0], 'tax' => null]])->assertCreated()->assertJsonPath('data.grand_total', '118.00');
        $this->sell([[...$this->items[0], 'tax' => 0]])->assertCreated()->assertJsonPath('data.grand_total', '100.00');
        $this->sell([[...$this->items[0], 'tax' => 5]])->assertCreated()->assertJsonPath('data.grand_total', '105.00');
        $this->sell([$this->items[1]])->assertCreated()->assertJsonPath('data.grand_total', '100.00'); // This product has no tax.

        // POS Old prices include the tax: the customer pays the same, and the tax inside it is recorded.
        $line = ['barcodeId' => $this->items[0]['productId'], 'variantId' => $this->items[0]['variantId'], 'qty' => 1, 'price' => 118];
        $this->postJson('/api/pos-old-sales', ['paidCash' => 118, 'items' => [$line]])->assertCreated()
            ->assertJsonPath('data.grand_total', '118.00')->assertJsonPath('data.tax_amount', '18.00');
    }

    public function test_the_saved_bill_carries_the_scanned_label_and_the_remarks(): void
    {
        $customer = Customer::create(['store_id' => $this->store, 'name' => 'Anu', 'code' => 'ANU', 'is_active' => true]);
        $sale = $this->sell([$this->items[0]], ['saleSaveAs' => null, 'isCredit' => true, 'cashAmount' => 0, 'customerId' => $customer->id, 'remarks' => 'Pays on Monday'])
            ->assertCreated()->assertJsonPath('data.items.0.barcode.barcode', 'TEMP-PERF-0001')->json('data');
        $this->getJson('/api/pos-sales/'.$sale['id'])->assertOk()->assertJsonPath('data.items.0.barcode.barcode', 'TEMP-PERF-0001')
            ->assertJsonPath('data.remarks', 'Pays on Monday');
        $this->getJson('/api/pos-old-sales/last-receipt')->assertOk()->assertJsonPath('data.items.0.barcode.barcode', 'TEMP-PERF-0001');
    }

    public function test_the_receipt_of_a_bill_paid_with_a_return_has_the_goods_that_came_back(): void
    {
        $first = $this->sell([$this->items[0]])->json('data');
        $return = $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $first['id'], 'items' => [$this->items[0]]])->assertCreated()->json('data');
        $sale = $this->sell([$this->items[1]], ['appliedPosReturnId' => $return['id'], 'cashAmount' => 0])->assertCreated()->json('data');
        foreach ([$sale, $this->getJson('/api/pos-sales/'.$sale['id'])->assertOk()->json('data')] as $bill) {
            $this->assertSame('100.00', $bill['applied_return']['total_refund']);
            $this->assertSame('TEMP Performance Item 1', $bill['applied_return']['items'][0]['product']['name']);
        }
    }

    public function test_a_mobile_number_typed_without_a_name_keeps_the_customer(): void
    {
        $typed = fn (?string $name, ?string $mobile) => ['customer' => ['name' => $name, 'mobileNo' => $mobile]];
        $first = $this->sell([$this->items[0]], $typed(null, '9000000001'))->assertCreated()->assertJsonPath('data.customer_name', '9000000001')->json('data.customer_id');
        $this->sell([$this->items[0]], $typed(null, '9000000001'))->assertCreated()->assertJsonPath('data.customer_id', $first);
        $this->sell([$this->items[0]], $typed('Ravi', '9000000001'))->assertCreated()->assertJsonPath('data.customer_name', 'Ravi');
        $this->sell([$this->items[0]], $typed(null, null))->assertCreated()->assertJsonPath('data.customer_id', null);
        $this->assertSame(2, Customer::count());
    }

    public function test_a_customer_typed_on_a_return_is_kept(): void
    {
        $this->postJson('/api/pos-returns', ['standalone' => true, 'customerName' => 'Meena', 'customerMobile' => '9000000002', 'items' => [[...$this->items[0], 'price' => 100]]])
            ->assertCreated()->assertJsonPath('data.customer.name', 'Meena')->assertJsonPath('data.customer.phone', '9000000002');
    }

    public function test_both_bill_lists_search_by_number_customer_product_and_barcode(): void
    {
        $ravi = Customer::create(['store_id' => $this->store, 'name' => 'Ravi', 'code' => 'RAVI', 'phone' => '9000000003', 'is_active' => true]);
        $first = $this->sell([$this->items[0]], ['customerId' => $ravi->id])->json('data');
        $this->sell([$this->items[1]])->assertCreated();
        foreach (['/api/pos-sales', '/api/pos-old-sales'] as $list) {
            $this->getJson($list)->assertOk()->assertJsonCount(2, 'data');
            foreach (['customerName=ravi', 'customerName=9000000003', 'product=Item 1', 'barcode=PERF-0001', 'search=ravi', 'billNo='.$first['bill_no']] as $query) {
                $this->getJson("$list?$query")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first['id']);
            }
            $this->getJson("$list?customerName=ravi&all=true")->assertOk()->assertJsonCount(1, 'data');
            $this->getJson("$list?product=nothing")->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_the_return_list_has_its_date_user_counter_quantity_amount_and_printed_bill_number(): void
    {
        $sale = $this->sell([[...$this->items[0], 'qty' => 3]])->json('data');
        $return = $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $sale['id'], 'items' => [[...$this->items[0], 'qty' => 2]]])->assertCreated()
            ->assertJsonPath('data.source_bill_no', $sale['bill_no'])->json('data');
        foreach (['/api/pos-returns', '/api/pos-returns?all=true', '/api/pos-returns?search=RR/'.$return['id'], '/api/pos-returns?search='.$sale['bill_no'], '/api/pos-returns?search=Item 1'] as $list) {
            $row = $this->getJson($list)->assertOk()->assertJsonCount(1, 'data')->json('data.0');
            $this->assertSame([$sale['bill_no'], 'TEMP Performance Operator', 'TEMP Performance Till'], [$row['source_bill_no'], $row['user_name'], $row['counter_name']]);
            $this->assertEquals([2, 200], [$row['total_qty'], $row['amount']]);
            $this->assertNotEmpty($row['return_at']);
        }
        $this->getJson('/api/pos-returns?search=RR/999')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_cashier_gets_no_cost_margin_or_login_record_with_a_bill_and_a_manager_gets_the_cost(): void
    {
        Product::withoutGlobalScopes()->update(['cost_price' => 60]);
        $sale = $this->sell([$this->items[0]])->json('data');
        $return = $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $sale['id'], 'items' => [$this->items[0]]])->assertCreated()->json('data');
        $urls = ['/api/pos-sales', '/api/pos-sales/'.$sale['id'], '/api/pos-old-sales', '/api/pos-old-sales/last-receipt', '/api/touch-sales',
            '/api/pos-sales/stock-products', '/api/pos-sales/offline/catalog', '/api/barcodes/physical-stock?view=picker&all=1', '/api/pos-returns', '/api/pos-returns/'.$return['id']];
        foreach (['cashier' => false, 'manager' => true] as $role => $seesCost) {
            User::whereKey($this->user->id)->update(['role' => $role]);
            Sanctum::actingAs($this->user->fresh());
            foreach ($urls as $url) {
                $body = $this->getJson($url)->assertOk()->getContent();
                $this->assertSame($seesCost, (bool) preg_match('/"(cost|cost_price|margin_min|margin_max)":/', $body), "$role $url");
                $this->assertDoesNotMatchRegularExpression('/"(username|must_change_password|page_permissions|module_permissions)":/', $body, "$role $url");
            }
            $this->sell([$this->items[1]])->assertCreated();
            $this->assertSame(60.0, (float) PosSaleItem::latest('id')->value('cost_price'), 'the bill still keeps its cost');
        }
    }

    public function test_the_bill_names_the_customer_and_the_place_of_supply_for_a_gst_invoice(): void
    {
        $store = Store::findOrFail($this->store);
        $store->forceFill(['state' => 'Tamil Nadu', 'gstin' => '33AAAAA0000A1Z5'])->save();
        $city = SystemConfiguration::create(['store_id' => $store->id, 'key' => 'city', 'value' => 'Kochi', 'is_active' => true]);
        $customer = Customer::forceCreate(['store_id' => $store->id, 'name' => 'Kerala Traders', 'code' => 'KT', 'phone' => '9876500001', 'city' => (string) $city->id, 'gstin' => '32AAAAA0000A1Z7', 'is_active' => true]);
        $sale = fn (array $extra) => $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 100,
            'items' => [$this->items[0]], ...$extra])->assertCreated();

        $sale(['customerId' => $customer->id])->assertJsonPath('data.customer.gstin', '32AAAAA0000A1Z7')->assertJsonPath('data.customer.city', 'Kochi')
            ->assertJsonPath('data.place_of_supply', '32-Kerala');
        $sale([])->assertJsonPath('data.place_of_supply', '33-Tamil Nadu');
    }

    public function test_the_day_summary_counts_a_bill_made_after_midnight_on_its_own_day(): void
    {
        $sale = $this->sell([$this->items[0]])->json('data');
        DB::table('pos_sales')->where('id', $sale['id'])->update(['sale_date' => '2026-11-30 19:30:00', 'subtotal' => 90, 'discount_amount' => 10, 'tax_amount' => 5, 'grand_total' => 95]);
        $rows = fn (string $mode, string $more = '') => $this->getJson("/api/pos-sales/summary-report?mode=$mode&from=2026-12-01&to=2026-12-01&company_id={$this->store}$more")->assertOk()->json('data.rows');

        $this->assertSame('2026-12-01', $rows('date_summary')[0]['sale_date']);
        $day = collect($rows('day_metrics', '&day=2026-12-01'))->pluck('value', 'detail');
        $this->assertEquals([1, 100, 95], [$day['Total Bills Count'], $day['Gross Value (INR)'], $day['Net Sales Total (INR)']]);
        $this->assertCount(1, $rows('bill_detail', '&billNo='.$sale['bill_no']));
    }
}
