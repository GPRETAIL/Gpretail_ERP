<?php

namespace Tests\Feature\Tenancy;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The ticks in User Access decide for the books, GST returns, purchase orders and store transfers too. */
class BooksPageRightsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create(['name' => 'Main', 'code' => 'BOOK-'.Str::random(8), 'is_active' => true]);
    }

    /** @param  array<string, string>|null  $pages  page => ticks, "vaed"; null is a person with no saved page list */
    private function actAs(string $role, ?array $pages): void
    {
        $grants = $pages === null ? null : array_map(fn (string $ticks) => ['view' => str_contains($ticks, 'v'), 'add' => str_contains($ticks, 'a'),
            'edit' => str_contains($ticks, 'e'), 'delete' => str_contains($ticks, 'd')], $pages);
        Sanctum::actingAs(User::factory()->create(['username' => $role.'-'.Str::random(6), 'role' => $role, 'store_id' => $this->store->id,
            'is_active' => true, 'page_permissions' => $grants]));
    }

    private function refused(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertForbidden()->assertJsonPath('code', 'PAGE_ACCESS_DENIED');
    }

    /** Past the page check: whatever the controller answers to an empty request, it is not a refusal. */
    private function letThrough(string $method, string $uri): void
    {
        $response = $this->json($method, $uri);
        $this->assertNotContains($response->status(), [403, 500], $method.' '.$uri.' '.$response->getContent());
    }

    public function test_view_only_ticks_do_not_let_an_accountant_change_the_books(): void
    {
        $this->actAs('accountant', array_fill_keys(['/finance/voucher-entry', '/finance/manage-ledger', '/finance/opening-balance', '/finance/daybook'], 'v'));
        $this->letThrough('GET', '/api/accounting/daybook');
        $this->letThrough('GET', '/api/accounting/accounts');
        $this->letThrough('GET', '/api/opening-balances/ledgers');
        foreach ([['POST', '/api/accounting/vouchers'], ['PUT', '/api/accounting/vouchers/1'], ['DELETE', '/api/accounting/vouchers/1'], ['POST', '/api/accounting/accounts'],
            ['DELETE', '/api/accounting/accounts/1'], ['POST', '/api/accounting/repost'], ['PUT', '/api/opening-balances/ledgers'], ['POST', '/api/opening-balances/bills'],
            ['POST', '/api/opening-balances/bills/import'], ['DELETE', '/api/opening-balances/bills/1']] as [$method, $uri]) {
            $this->refused($method, $uri);
        }
    }

    public function test_a_manager_with_only_the_billing_page_opens_no_books_and_no_purchase_order(): void
    {
        $this->actAs('manager', ['/sales/pos-sales' => 'vaed']);
        foreach (['accounting/home', 'accounting/accounts', 'accounting/accounts/1/ledger', 'accounting/daybook', 'accounting/trial-balance', 'accounting/profit-loss', 'accounting/balance-sheet',
            'accounting/outstanding?side=payable', 'accounting/summary/outstanding?side=receivable', 'accounting/summary/voucher_lines', 'accounting/summary-layouts',
            'gst/gstr1', 'gst/gstr3b', 'opening-balances/bills', 'purchase-orders', 'purchase-orders/suggestions', 'stock-outwards'] as $uri) {
            $this->refused('GET', '/api/'.$uri);
        }
        foreach (['purchase-orders', 'purchase-orders/generate', 'purchase-orders/1/approve', 'purchase-orders/1/cancel', 'purchase-orders/1/close'] as $uri) {
            $this->refused('POST', '/api/'.$uri);
        }
    }

    #[DataProvider('onePageEach')]
    public function test_one_ticked_page_opens_its_own_report_and_not_the_next_one(string $page, string $opens, string $refuses): void
    {
        $this->actAs('accountant', [$page => 'v']);
        $this->letThrough('GET', '/api/'.$opens);
        $this->refused('GET', '/api/'.$refuses);
    }

    public static function onePageEach(): array
    {
        return [
            'payable' => ['/finance/payable', 'accounting/outstanding?side=payable', 'accounting/outstanding?side=receivable'],
            'receivable summary' => ['/finance/receivable', 'accounting/summary/outstanding?side=receivable&layout=age', 'accounting/summary/outstanding?side=payable&layout=age'],
            'trading account' => ['/finance/trading-account', 'accounting/profit-loss', 'accounting/balance-sheet'],
            'balance sheet' => ['/finance/balance-sheet', 'accounting/balance-sheet', 'accounting/profit-loss'],
            'trial balance' => ['/finance/trial-balance', 'accounting/trial-balance', 'accounting/daybook'],
            'gstr-1' => ['/finance/gstr-1', 'gst/gstr1', 'gst/gstr3b'],
            'voucher entry reads its ledgers' => ['/finance/voucher-entry', 'accounting/accounts', 'accounting/home'],
            'direct purchase picks an order' => ['/warehouse/direct-purchase', 'purchase-orders', 'purchase-orders/suggestions'],
            'reorder status' => ['/analytical/reorder-status', 'purchase-orders/suggestions', 'purchase-orders'],
        ];
    }

    public function test_a_person_without_a_page_list_keeps_what_the_role_gives(): void
    {
        $this->actAs('accountant', null);
        $this->letThrough('GET', '/api/accounting/trial-balance');
        $this->letThrough('POST', '/api/accounting/vouchers');
        $this->actAs('manager', null);
        $this->letThrough('GET', '/api/purchase-orders');
        $this->letThrough('GET', '/api/gst/gstr3b');
        $this->actAs('cashier', null);
        $this->getJson('/api/accounting/daybook')->assertForbidden()->assertJsonPath('code', 'PERMISSION_DENIED');
    }

    public function test_store_staff_open_the_transfer_and_order_pages_their_preset_ticks(): void
    {
        $presets = json_decode(file_get_contents(config_path('role_page_presets.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach (['store_user', 'warehouse_user'] as $role) {
            Sanctum::actingAs(User::factory()->create(['username' => $role, 'role' => $role, 'store_id' => $this->store->id, 'is_active' => true, 'page_permissions' => $presets[$role]]));
            foreach (['stock-outwards', 'purchase-orders', 'purchase-orders/suggestions', 'stock-audits'] as $uri) {
                $this->letThrough('GET', '/api/'.$uri);
            }
            $this->letThrough('POST', '/api/purchase-orders');
            $this->letThrough('POST', '/api/stock-outwards/1/receive');
        }
        // The Stock Inward page alone receives a transfer; it does not send one.
        $this->actAs('store_user', ['/store/stock-inward' => 'vaed']);
        $this->letThrough('GET', '/api/stock-outwards');
        $this->refused('POST', '/api/stock-outwards');
    }

    /** A tick the server would always refuse is a promise the page cannot keep. */
    public function test_the_presets_do_not_tick_what_the_role_may_never_do(): void
    {
        $presets = json_decode(file_get_contents(config_path('role_page_presets.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach (['store_user', 'warehouse_user'] as $role) {
            $this->assertSame(['view' => true, 'add' => true, 'edit' => false, 'delete' => false], $presets[$role]['/store/physical-stock-audit'], $role);
        }
        foreach (['cashier', 'accountant', 'store_user', 'warehouse_user'] as $role) {
            $this->assertFalse($presets[$role]['/hrms/leave']['edit'], $role.' cannot approve leave');
        }
        $this->assertTrue($presets['supervisor']['/hrms/leave']['edit']);
    }

    public function test_the_store_groups_addresses_that_changed_real_stores_are_gone(): void
    {
        $this->actAs('super_admin', null);
        foreach ([['POST', ''], ['PUT', '/'.$this->store->id], ['DELETE', '/'.$this->store->id]] as [$method, $id]) {
            $this->assertContains($this->json($method, '/api/user-access/store-groups'.$id, ['name' => 'Renamed'])->status(), [404, 405]);
        }
        $this->assertDatabaseCount('stores', 1);
        $this->assertDatabaseHas('stores', ['id' => $this->store->id, 'name' => 'Main']);
    }
}
