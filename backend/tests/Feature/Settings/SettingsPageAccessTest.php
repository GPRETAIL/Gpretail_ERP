<?php

namespace Tests\Feature\Settings;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SettingsPageAccessTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create(['name' => 'Main', 'code' => 'SET-'.Str::random(8), 'is_active' => true]);
    }

    private function actAs(array $pages): void
    {
        $all = ['view' => true, 'add' => true, 'edit' => true, 'delete' => true];
        Sanctum::actingAs(User::factory()->create(['username' => 'mgr-'.Str::random(6), 'role' => 'manager', 'store_id' => $this->store->id,
            'is_active' => true, 'page_permissions' => array_fill_keys($pages, $all)]));
    }

    public function test_the_connector_download_follows_the_printing_configuration_page(): void
    {
        $this->actAs(['/settings/printing-configuration']);
        $this->get('/api/local-printer-service/installer')->assertOk();

        $this->actAs(['/sales/pos-sales']);
        $this->getJson('/api/local-printer-service/installer')->assertForbidden();
    }

    public function test_any_user_who_prints_can_read_the_receipt_settings_and_printer_routing(): void
    {
        $this->actAs(['/sales/pos-sales']);
        $this->getJson('/api/sales-customization')->assertOk();
        $this->getJson('/api/printer-configs/resolve')->assertSuccessful();
        $this->getJson('/api/local-printer-service/meta')->assertOk();
        // Changing the receipt settings still needs the Sales Customisation page.
        $this->putJson('/api/sales-customization', [])->assertForbidden();
    }

    public function test_payroll_settings_follow_the_payroll_settings_page(): void
    {
        $this->actAs(['/hrms/payroll-settings']);
        $this->getJson('/api/payroll/settings')->assertOk();

        $this->actAs(['/settings/application-settings']);
        $this->getJson('/api/payroll/settings')->assertForbidden();
    }

    public function test_printer_routing_lists_user_names_for_anyone_with_the_printing_page(): void
    {
        $this->actAs(['/settings/printing-configuration']);
        $names = $this->getJson('/api/user-access/names')->assertOk()->json('data');
        $this->assertNotEmpty($names);
        $this->assertSame(['id', 'name'], array_keys($names[0]));
        // The full user admin list stays admin-only.
        $this->getJson('/api/user-access')->assertForbidden();

        $this->actAs(['/sales/pos-sales']);
        $this->getJson('/api/user-access/names')->assertForbidden();
    }
}
