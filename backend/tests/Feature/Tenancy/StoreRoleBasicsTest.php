<?php

namespace Tests\Feature\Tenancy;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Store User and Warehouse User: their own account always works, everything else follows their pages. */
class StoreRoleBasicsTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return ['store user' => ['store_user', '/api/stock-audits', '/api/suppliers'], 'warehouse user' => ['warehouse_user', '/api/stock-audits', '/api/customers']];
    }

    private function signIn(string $role, ?array $pages): void
    {
        $store = Store::create(['name' => 'Main', 'code' => 'RB-'.Str::random(6), 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['username' => $role.'-'.Str::random(6), 'role' => $role, 'store_id' => $store->id, 'is_active' => true, 'page_permissions' => $pages]));
    }

    private function assertOwnAccountWorks(): void
    {
        foreach (['auth/me', 'notifications/unread-count', 'notifications/banners', 'local-server-config', 'local-server-config/runtime', 'user-table-preferences/store.stock-audits'] as $path) {
            $this->assertSame(200, $this->getJson("/api/$path")->status(), $path);
        }
        $this->putJson('/api/user-table-preferences/store.stock-audits', ['preferences' => ['columns' => []]])->assertSuccessful();
    }

    #[DataProvider('roles')]
    public function test_the_own_account_works_and_pages_stay_as_ticked(string $role, string $open, string $closed): void
    {
        $this->signIn($role, ['/store/physical-stock-audit' => ['view' => true, 'add' => false, 'edit' => false, 'delete' => false]]);
        $this->assertOwnAccountWorks();
        $this->getJson($open)->assertOk();
        $this->getJson($closed)->assertForbidden();
        $this->postJson('/api/stock-audits', ['scope_type' => 'store'])->assertForbidden();
        foreach (['employees', 'pos-sales', 'accounting/profit-loss', 'user-access/groups'] as $path) {
            $this->assertSame(403, $this->getJson("/api/$path")->status(), $path);
        }
    }

    #[DataProvider('roles')]
    public function test_an_account_saved_without_a_page_list_reads_only_the_roles_standard_pages(string $role, string $open, string $closed): void
    {
        $this->signIn($role, null);
        $this->assertOwnAccountWorks();
        $this->getJson($open)->assertOk();
        $this->getJson($closed)->assertForbidden();
        $this->postJson('/api/customers', ['name' => 'X'])->assertForbidden();
        $this->getJson('/api/user-access/groups')->assertForbidden();
    }
}
