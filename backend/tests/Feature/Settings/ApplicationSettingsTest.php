<?php

namespace Tests\Feature\Settings;

use App\Models\Store;
use App\Models\User;
use App\Services\Messaging\MessagingSettings;
use App\Services\Settings\InvoiceMargins;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Application Settings: the values shown, and who last changed each of them. */
class ApplicationSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create(['name' => 'Settings store', 'code' => 'SETTINGS', 'is_active' => true]);
        $this->as('admin');
    }

    private function as(string $role, ?Store $store = null, string $name = ''): User
    {
        $store ??= $this->store;
        $user = User::firstOrCreate(['username' => "set-$role-$store->id$name"], ['name' => $name ?: ucfirst($role), 'email' => "$role$store->id$name@set.test", 'password' => 'secret-pass', 'role' => $role, 'store_id' => $store->id, 'is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function page(): array
    {
        return $this->getJson('/api/v1/application-settings')->assertOk()->json('data');
    }

    public function test_a_new_store_shows_the_values_in_use_and_no_changes(): void
    {
        $data = $this->page();
        $this->assertSame([], $data['changes']);
        $this->assertSame('supervisor', $data['values']['audit']['approve_role']);
        $this->assertSame('09:30', $data['values']['attendance']['shift_start']);
        $this->assertEquals(12, $data['values']['payroll']['pf.employee_pct']);
        $this->assertSame('No professional tax', $data['values']['payroll']['pt_state']);
        $this->assertEquals(['selling_percent' => 25, 'mrp_percent' => 35], $data['values']['invoice']);
        $this->assertSame(['sms' => false, 'whatsapp' => false, 'email' => false], $data['values']['messaging']);
        $this->assertSame(30, $data['values']['crm']['groups']['new_days']);
    }

    public function test_only_an_administrator_opens_it(): void
    {
        foreach (['cashier', 'supervisor', 'manager'] as $role) {
            $this->as($role);
            $this->getJson('/api/v1/application-settings')->assertForbidden();
        }
    }

    public function test_a_sales_save_notes_only_what_changed(): void
    {
        $save = fn (array $data) => $this->postJson('/api/v1/sales-customization', ['companyId' => $this->store->id, 'settingsSection' => 'sales', ...$data])->assertOk();
        $save(['saleSaveAs' => 'paid_settled', 'creditNoteExpiryDays' => 90]);
        $this->assertTrue($this->page()['changes']['sales.saleSaveAs']['first']);
        DB::table('setting_changes')->delete();

        $this->as('admin', null, 'Meena');
        $save(['saleSaveAs' => 'unsettled', 'creditNoteExpiryDays' => '90']);
        $data = $this->page();
        $this->assertSame('unsettled', $data['values']['sales']['saleSaveAs']);
        $this->assertSame(['sales.saleSaveAs'], array_keys($data['changes']));
        $this->assertSame('Meena', $data['changes']['sales.saleSaveAs']['by']);
        $this->assertFalse($data['changes']['sales.saleSaveAs']['first']);

        $this->travel(1)->hours();
        $this->as('admin');
        $save(['saleSaveAs' => 'paid_settled']);
        $again = $this->page()['changes']['sales.saleSaveAs'];
        $this->assertSame('Admin', $again['by']);
        $this->assertGreaterThan($data['changes']['sales.saleSaveAs']['at'], $again['at']);
        $this->assertSame(1, DB::table('setting_changes')->count());
    }

    public function test_every_settings_page_is_followed(): void
    {
        $this->putJson('/api/v1/loyalty/settings', ['enabled' => true, 'spend_per_point' => 50, 'redeem_value' => 1, 'min_points' => 100, 'max_percent' => 50, 'expiry_months' => 12, 'otp_required' => true])->assertOk();
        $this->putJson('/api/v1/loyalty/tiers', ['tiers' => [['name' => 'Gold', 'min_spend' => 5000, 'multiplier' => 2]]])->assertOk();
        $payroll = $this->getJson('/api/v1/payroll/settings')->json('data.settings');
        $payroll['pf']['enabled'] = false;
        $this->putJson('/api/v1/payroll/settings', $payroll)->assertOk();
        $this->putJson('/api/v1/attendance/settings', ['shift_start' => '10:00'])->assertOk();
        $this->putJson('/api/v1/stock-audits/settings', ['approve_role' => 'manager', 'reason_required' => true, 'blind' => true, 'uncounted' => 'keep'])->assertOk();
        $this->store->refresh()->update(['customer_group_rules' => ['new_days' => 20]]);
        InvoiceMargins::save(['selling_percent' => 40]);

        $data = $this->page();
        foreach (['loyalty.spend_per_point', 'loyalty.tiers', 'payroll.pf.enabled', 'attendance.shift_start', 'audit.approve_role', 'crm.groups', 'invoice.selling_percent'] as $key) {
            $this->assertSame('Admin', $data['changes'][$key]['by'] ?? null, $key);
        }
        foreach (['loyalty.redeem_value', 'attendance.late_cutoff', 'audit.blind'] as $key) {
            $this->assertArrayNotHasKey($key, $data['changes']);
        }
        $this->assertArrayNotHasKey('payroll.esi.enabled', $data['changes']);
        $this->assertArrayNotHasKey('invoice.mrp_percent', $data['changes']);
        $this->assertEquals([['name' => 'Gold', 'min_spend' => 5000, 'multiplier' => 2]], $data['values']['loyalty']['tiers']);
        $this->assertFalse($data['values']['payroll']['pf.enabled']);
    }

    public function test_keys_and_passwords_never_leave_and_a_test_message_is_not_a_change(): void
    {
        $messaging = app(MessagingSettings::class);
        $messaging->save($this->store->id, 'sms', ['enabled' => true, 'auth_key' => 'top-secret-key', 'sender_id' => 'VYNRIX']);
        $this->store->update(['backup_settings' => ['schedule_enabled' => true, 'schedule_time' => '02:00', 'oci_secret_access_key' => 'cloud-secret', 'encryption_password_encrypted' => 'enc-secret'],
            'receipt_customization' => ['paymentQrImageUrl' => 'data:image/png;base64,AAAA', 'documentDesign' => ['accent' => '#112233']]]);
        $body = $this->getJson('/api/v1/application-settings')->assertOk();
        $this->assertTrue($body->json('data.values.messaging.sms'));
        $this->assertTrue($body->json('data.values.sales.documentDesign'));
        $this->assertSame('02:00', $body->json('data.values.backup.schedule_time'));
        $this->assertTrue($body->json('data.values.backup.encrypted'));
        foreach (['top-secret', 'cloud-secret', 'enc-secret', 'VYNRIX', 'base64'] as $secret) {
            $this->assertStringNotContainsString($secret, $body->getContent());
            $this->assertStringNotContainsString($secret, json_encode(DB::table('setting_changes')->get()));
        }

        DB::table('setting_changes')->delete();
        $messaging->save($this->store->id, 'email', ['enabled' => false, 'smtp_password' => '']); // Saved as it was: off and empty.
        $messaging->recordTest($this->store->id, 'sms', true, 'Sent');
        $messaging->save($this->store->id, 'sms', ['enabled' => true, 'sender_id' => 'VYNRIX']);
        $this->assertSame([], $this->page()['changes']);
        $messaging->save($this->store->id, 'sms', ['enabled' => true, 'auth_key' => 'another-key', 'sender_id' => 'VYNRIX']);
        $this->assertArrayHasKey('messaging.sms', $this->page()['changes']);
    }

    public function test_work_without_a_signed_in_user_is_not_a_change_and_stores_stay_apart(): void
    {
        $this->app['auth']->forgetGuards();
        $this->store->update(['backup_settings' => ['schedule_enabled' => true]]);
        $this->assertSame(0, DB::table('setting_changes')->count());

        $this->as('admin');
        $this->store->update(['backup_settings' => ['schedule_enabled' => false]]);
        $this->assertArrayHasKey('backup.schedule_enabled', $this->page()['changes']);
        $other = Store::create(['name' => 'Other store', 'code' => 'OTHERSET', 'is_active' => true]);
        $this->as('admin', $other);
        $this->assertSame([], $this->page()['changes']);
    }
}
