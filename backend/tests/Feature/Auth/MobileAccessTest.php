<?php

namespace Tests\Feature\Auth;

use App\Models\PlatformActivation;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileAccessTest extends TestCase
{
    use RefreshDatabase;

    private string $privateKeyPem = '';

    protected function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519, 'config' => base_path('tests/Fixtures/openssl.cnf')]);
        openssl_pkey_export($key, $this->privateKeyPem, null, ['config' => base_path('tests/Fixtures/openssl.cnf')]);
        config(['platform.licence_public_keys' => ['dev' => openssl_pkey_get_details($key)['key']]]);
    }

    private function fixture(bool $mobile = true): array
    {
        $activation = PlatformActivation::create(['company_code' => 'CMP-MOBILE', 'activated' => true,
            'status' => 'active', 'tenant_admin_email' => 'tenant@example.test', 'deployment_id' => (string) Str::uuid()]);
        $store = Store::create(['name' => 'Mobile branch', 'code' => 'STR-MOBILE', 'platform_company_code' => $activation->company_code,
            'platform_store_id' => 42, 'activated_at' => now(), 'is_active' => true]);
        $user = User::factory()->create(['username' => Str::random(16), 'store_id' => $store->id, 'platform_company_code' => $activation->company_code,
            'role' => 'user', 'mobile_access' => true, 'module_permissions' => ['masters' => ['view' => true]]]);
        $claims = ['iss' => 'vx-admin', 'aud' => 'next-erp', 'kid' => 'dev', 'sub' => $store->code,
            'company_code' => $activation->company_code, 'store_id' => 42, 'deployment_id' => $activation->deployment_id,
            'status' => 'active', 'subscription_status' => 'active', 'iat' => now()->subHour()->timestamp,
            'exp' => now()->addDay()->timestamp, 'activeTill' => now()->addMonth()->timestamp,
            'offline_until' => now()->addDays(2)->timestamp,
            'entitlements' => ['channels' => ['mobile' => $mobile], 'sections' => ['masters' => 'all', 'sales' => 'all']]];
        $store->update(['platform_licence_token' => $this->sign($claims)]);

        return [$user, $store, $claims, $activation];
    }

    private function sign(array $claims): string
    {
        $encode = fn ($value) => rtrim(strtr(base64_encode(json_encode($value)), '+/', '-_'), '=');
        $input = $encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => 'dev']).'.'.$encode($claims);
        openssl_sign($input, $signature, $this->privateKeyPem, null);

        return $input.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    private function clientSession(User $user, string $client = 'mobile'): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('test', ['client:'.$client])->plainTextToken);
    }

    public function test_mobile_session_requires_signed_subscription_even_if_headers_are_removed_or_forged(): void
    {
        [$user] = $this->fixture(false);
        $this->clientSession($user);
        $this->withHeader('X-Client-Type', 'web')->getJson('/api/products')->assertForbidden()->assertJsonPath('code', 'MOBILE_SUBSCRIPTION_REQUIRED');
        $this->getJson('/api/mobile/access')->assertOk()->assertJsonPath('data.mobile_session', true)
            ->assertJsonPath('data.stores.0.allowed', false)->assertJsonPath('data.stores.0.reason', 'MOBILE_SUBSCRIPTION_REQUIRED');
    }

    public function test_mobile_add_screens_need_add_on_their_page_and_view_on_what_they_pick_from(): void
    {
        [$user, $store, $claims] = $this->fixture();
        // A permission change signs the user out, so each check starts a fresh session.
        $screens = function () use ($user) {
            $this->clientSession($user->fresh());

            return $this->getJson('/api/mobile/access')->assertOk()->json('data.stores.0.screens');
        };

        // View-only product page: the product list, but no Add Product.
        $user->update(['page_permissions' => ['/masters/product' => ['view' => true]]]);
        $this->assertContains('inventory', $screens());
        $this->assertNotContains('add_product', $screens());

        $pages = ['/masters/product' => ['view' => true, 'add' => true], '/masters/supplier' => ['view' => true]];
        $user->update(['page_permissions' => $pages, 'module_permissions' => ['masters' => ['view' => true, 'add' => true]]]);
        $this->assertNotContains('add_product', $screens()); // A "user" role cannot add masters on the web either.
        $user->update(['role' => 'manager']);
        $this->assertContains('add_product', $screens());
        $this->assertNotContains('new_purchase', $screens());

        // Mobile access needs "add" both on the page and in the user's mobile modules.
        // Purchases need the warehouse section in the subscription and "add" there, plus the supplier and product lists.
        $claims['entitlements']['sections']['warehouse'] = 'all';
        $store->update(['platform_licence_token' => $this->sign($claims)]);
        $user->update(['page_permissions' => $pages + ['/warehouse/direct-purchase' => ['view' => true, 'add' => true], '/warehouse/invoice' => ['view' => true, 'add' => true]],
            'module_permissions' => ['masters' => ['view' => true, 'add' => true], 'warehouse' => ['view' => true, 'add' => true]]]);
        $this->assertContains('new_purchase', $screens());
        $this->assertContains('scan_invoice', $screens());
        // The LR workflow: each step needs "add" on its page and view on the steps it picks from.
        $this->assertNotContains('lr_entry', $screens());
        $lr = ['/warehouse/transport-entry' => ['view' => true, 'add' => true]];
        $user->update(['page_permissions' => $pages + $lr + ['/warehouse/invoice' => ['view' => true, 'add' => true]]]);
        $this->assertContains('lr_entry', $screens());
        $this->assertContains('invoice_entry', $screens());
        $this->assertNotContains('inventory_entry', $screens());
        $user->update(['page_permissions' => $pages + $lr + ['/warehouse/invoice' => ['view' => true, 'add' => true], '/warehouse/inventory-entry' => ['view' => true, 'add' => true]]]);
        $this->assertContains('inventory_entry', $screens());
        $this->assertNotContains('barcodes', $screens());
        $user->update(['page_permissions' => $pages + ['/warehouse/barcode' => ['view' => true, 'add' => true]]]);
        $this->assertContains('barcodes', $screens());
        $user->update(['page_permissions' => $pages + $lr + ['/warehouse/direct-purchase' => ['view' => true, 'add' => true], '/warehouse/invoice' => ['view' => true, 'add' => true]]]);

        $user->update(['page_permissions' => $pages + ['/warehouse/direct-purchase' => ['view' => true], '/warehouse/invoice' => ['view' => true]]]);
        $this->assertNotContains('new_purchase', $screens());
        $this->assertNotContains('scan_invoice', $screens());
    }

    public function test_mobile_business_profile_edits_only_what_the_web_allows(): void
    {
        [$user, $store, $claims] = $this->fixture();
        $claims['entitlements']['sections']['settings'] = 'all';
        $store->update(['platform_licence_token' => $this->sign($claims), 'gstin' => '33AAAAA0000A1Z5']);
        $session = function () use ($user) {
            $this->clientSession($user->fresh());

            return $this->getJson('/api/mobile/access')->assertOk()->json('data.stores.0.screens');
        };

        $user->update(['page_permissions' => ['/settings/company' => ['view' => true]], 'module_permissions' => ['settings' => ['view' => true]]]);
        $screens = $session();
        $this->assertContains('business_profile', $screens);
        $this->assertNotContains('business_profile_edit', $screens);
        $this->putJson('/api/companies/'.$store->id, ['contact_person' => 'Owner'])->assertForbidden();

        $user->update(['page_permissions' => ['/settings/company' => ['view' => true, 'edit' => true]], 'module_permissions' => ['settings' => ['view' => true, 'edit' => true]]]);
        $this->assertNotContains('business_profile_edit', $session()); // Only an admin role manages settings.
        $user->update(['role' => 'admin']);
        $this->assertContains('business_profile_edit', $session());
        $this->getJson('/api/companies/'.$store->id)->assertOk()->assertJsonPath('data.locked_fields', fn ($fields) => in_array('gstin', $fields, true));

        // A store set up in Vynerix Admin keeps its GSTIN there; the contact person and PAN are the shop's to change.
        $this->putJson('/api/companies/'.$store->id, ['contact_person' => 'Owner', 'tan_pan' => 'ABCDE1234F', 'gstin' => '29BBBBB1111B1Z1'])->assertOk();
        $store->refresh();
        $this->assertSame('Owner', $store->contact_person);
        $this->assertSame('ABCDE1234F', $store->tan_pan);
        $this->assertSame('33AAAAA0000A1Z5', $store->gstin);
    }

    public function test_mobile_grants_restrict_reads_writes_and_other_modules(): void
    {
        [$user] = $this->fixture();
        $this->clientSession($user);
        $this->getJson('/api/products')->assertOk();
        $this->postJson('/api/sizes', ['name' => 'Denied'])->assertForbidden()->assertJsonPath('code', 'MODULE_ACCESS_DENIED');
        $this->getJson('/api/pos-sales')->assertForbidden();
        $user->update(['module_permissions' => ['masters' => ['view' => true, 'add' => true]]]);
        $this->clientSession($user->fresh());
        $response = $this->postJson('/api/sizes', ['name' => 'Allowed']);
        $this->assertSame(201, $response->status(), $response->getContent());
    }

    public function test_mobile_billing_reaches_services_and_customer_special_prices(): void
    {
        [$user, $store, $claims] = $this->fixture();
        $store->update(['platform_licence_token' => $this->sign(array_replace($claims, ['entitlements' => ['channels' => ['mobile' => true],
            'sections' => ['masters' => 'all', 'sales' => 'all', 'crm' => 'all']]]))]);
        $user->update(['module_permissions' => ['masters' => ['view' => true], 'crm' => ['view' => true]]]);
        $this->clientSession($user->fresh());
        $this->getJson('/api/services')->assertOk();
        // Reaches the controller (no such customer) instead of "not available to mobile sessions".
        $this->getJson('/api/customers/999999/prices')->assertNotFound();
    }

    public function test_me_reports_which_kind_of_session_it_is(): void
    {
        [$user] = $this->fixture();
        $this->clientSession($user);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.auth_client', 'mobile');
        $this->clientSession($user, 'web');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.auth_client', 'web');
    }

    public function test_offline_bills_are_reachable_from_a_mobile_session_with_sales_access(): void
    {
        [$user] = $this->fixture();
        $this->clientSession($user);
        $this->getJson('/api/pos-sales/offline/review')->assertForbidden()->assertJsonPath('code', 'MODULE_ACCESS_DENIED'); // no Sales grant
        $user->update(['role' => 'manager', 'module_permissions' => ['sales' => ['view' => true, 'add' => true]]]);
        $this->clientSession($user->fresh());
        $response = $this->getJson('/api/pos-sales/offline/review');
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->getJson('/api/pos-sales/offline/series')->assertOk();
    }

    public function test_tampered_expired_suspended_and_wrong_store_licences_fail_closed(): void
    {
        [$user, $store, $claims, $activation] = $this->fixture();
        $this->clientSession($user);
        foreach ([['activeTill' => now()->subSecond()->timestamp], ['store_id' => 999], ['deployment_id' => 'other']] as $change) {
            $store->update(['platform_licence_token' => $this->sign(array_replace($claims, $change))]);
            $this->getJson('/api/products')->assertForbidden()->assertJsonPath('code', 'STORE_SUBSCRIPTION_REQUIRED');
        }
        $store->update(['platform_licence_token' => $this->sign($claims).'tamper']);
        $this->getJson('/api/products')->assertForbidden();
        $store->update(['platform_licence_token' => $this->sign($claims)]);
        $activation->update(['status' => 'suspended']);
        $this->getJson('/api/products')->assertForbidden();
    }

    public function test_offline_grace_uses_verified_claims_and_web_does_not_require_mobile_addon(): void
    {
        [$user, $store, $claims] = $this->fixture(false);
        $claims['exp'] = now()->subMinute()->timestamp;
        $store->update(['platform_licence_token' => $this->sign($claims)]);
        $this->clientSession($user, 'web');
        $this->getJson('/api/products')->assertOk();
        $claims['entitlements']['channels']['mobile'] = true;
        $store->update(['platform_licence_token' => $this->sign($claims)]);
        $this->clientSession($user);
        $this->getJson('/api/products')->assertOk();
        $claims['offline_until'] = now()->subSecond()->timestamp;
        $store->update(['platform_licence_token' => $this->sign($claims)]);
        $this->getJson('/api/products')->assertForbidden();
    }

    public function test_user_access_editor_is_scoped_clamps_modules_and_revokes_old_sessions(): void
    {
        [$user, $store, , $activation] = $this->fixture();
        $oldToken = $user->createToken('old', ['client:mobile']);
        $admin = User::factory()->create(['username' => Str::random(16), 'role' => 'admin', 'store_id' => null,
            'email' => $activation->tenant_admin_email, 'platform_company_code' => $activation->company_code]);
        $this->clientSession($admin, 'web');
        $payload = ['web_access' => true, 'mobile_access' => true, 'module_permissions' => ['finance' => ['view' => true]]];
        $this->putJson('/api/user-access/'.$user->id.'/client-access', $payload)->assertUnprocessable();
        $payload['module_permissions'] = ['masters' => ['view' => true]];
        $this->putJson('/api/user-access/'.$user->id.'/client-access', $payload)->assertOk();
        $payload['mobile_access'] = false;
        $this->putJson('/api/user-access/'.$user->id.'/client-access', $payload)->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $oldToken->accessToken->id]);
        $other = User::factory()->create(['username' => Str::random(16), 'role' => 'user', 'store_id' => Store::create(['name' => 'Other', 'code' => 'OTHER', 'platform_company_code' => 'CMP-OTHER'])->id, 'platform_company_code' => 'CMP-OTHER']);
        $this->getJson('/api/user-access/'.$other->id.'/client-access')->assertNotFound();
    }

    public function test_company_user_limit_counts_staff_users_but_not_the_admin_logins_gp_admin_provisions(): void
    {
        [$user, $store, , $activation] = $this->fixture();
        $activation->update(['limits' => ['maxUsers' => 2]]);
        $admin = User::factory()->create(['username' => Str::random(16), 'role' => 'admin', 'store_id' => null,
            'email' => $activation->tenant_admin_email, 'platform_company_code' => $activation->company_code]);
        $storeAdmin = User::factory()->create(['username' => Str::random(16), 'role' => 'admin', 'store_id' => $store->id,
            'platform_identity' => 'store:42', 'platform_company_code' => $activation->company_code]);
        $this->clientSession($admin, 'web');
        $create = fn (string $name) => $this->postJson('/api/user-access', ['name' => $name, 'username' => Str::lower($name).Str::random(4),
            'password' => 'secret-pass', 'companyIds' => [$store->id]]);

        // The fixture's staff user is 1 of 2; neither admin login counts.
        $this->getJson('/api/user-access?all=1')->assertOk()->assertJsonPath('user_limit.limit', 2)->assertJsonPath('user_limit.count', 1);
        $second = $create('Second')->assertCreated()->json('data');
        $create('Third')->assertUnprocessable()->assertJsonPath('message', 'Your plan allows 2 users and all are in use. Switch off a user, or ask your Vynerix provider to raise the limit.');

        // Editing someone already counted, or an admin login, still works at the limit.
        $this->putJson('/api/user-access/'.$second['id'], ['name' => 'Second renamed'])->assertOk();
        $this->putJson('/api/user-access/'.$storeAdmin->id, ['name' => 'Store admin renamed'])->assertOk();

        // Switching a user off frees the place; switching them back on is refused while it is taken.
        $this->putJson('/api/user-access/'.$user->id, ['is_active' => false])->assertOk();
        $create('Third')->assertCreated();
        $this->putJson('/api/user-access/'.$user->id, ['is_active' => true])->assertUnprocessable();

        // The company admin is not counted even when an older install gave it a store.
        $admin->update(['store_id' => $store->id]);
        $this->getJson('/api/user-access?all=1')->assertOk()->assertJsonPath('user_limit.count', 2);

        // No limit set in GP Admin: no cap.
        $activation->update(['limits' => []]);
        $this->putJson('/api/user-access/'.$user->id, ['is_active' => true])->assertOk();
    }

    public function test_tenant_admin_can_sign_in_without_stores_to_reach_subscription_management(): void
    {
        $activation = PlatformActivation::create(['company_code' => 'CMP-EMPTY', 'activated' => true, 'status' => 'active', 'tenant_admin_email' => 'owner@example.test']);
        $admin = User::factory()->create(['username' => Str::random(16), 'role' => 'admin', 'store_id' => null, 'email' => $activation->tenant_admin_email,
            'platform_company_code' => $activation->company_code, 'password' => 'Password123']);
        $response = $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'Password123', 'client' => 'mobile'])->assertOk()->assertJsonPath('data.user.auth_client', 'mobile');
        $this->withToken($response->json('data.token'))->getJson('/api/mobile/access')->assertOk()
            ->assertJsonPath('data.tenant_admin', true)->assertJsonCount(0, 'data.stores');
        $this->getJson('/api/products')->assertForbidden();
    }

    public function test_multiple_stores_require_selection_and_validate_each_subscription_separately(): void
    {
        [$user, $store, $claims, $activation] = $this->fixture();
        $other = Store::create(['name' => 'Licensed sibling', 'code' => 'STR-SIBLING', 'is_active' => true,
            'platform_company_code' => $activation->company_code, 'platform_store_id' => 43, 'activated_at' => now()]);
        $other->update(['platform_licence_token' => $this->sign(array_replace($claims, ['sub' => $other->code, 'store_id' => 43]))]);
        $store->update(['platform_licence_token' => $this->sign(array_replace($claims, ['activeTill' => now()->subMinute()->timestamp]))]);
        $user->update(['role' => 'admin', 'store_id' => null, 'email' => $activation->tenant_admin_email, 'module_permissions' => null]);
        $this->clientSession($user->fresh());
        $this->getJson('/api/mobile/access')->assertJsonPath('data.stores.0.allowed', false)->assertJsonPath('data.stores.1.allowed', true);
        // All stores: reads cover only the store whose subscription is valid.
        $this->getJson('/api/products')->assertOk();
        $this->withHeader('X-Store-Id', (string) $store->id)->getJson('/api/products')->assertForbidden();
        $this->withHeader('X-Store-Id', (string) $other->id)->getJson('/api/products')->assertOk();
    }

    public function test_all_stores_reads_only_mobile_stores_that_allow_the_screen_and_saving_needs_one_store(): void
    {
        [$user, $store, $claims, $activation] = $this->fixture();
        $make = function (string $code, int $platformId, array $sections, bool $mobile = true) use ($claims, $activation) {
            $branch = Store::create(['name' => "Branch $code", 'code' => $code, 'is_active' => true,
                'platform_company_code' => $activation->company_code, 'platform_store_id' => $platformId, 'activated_at' => now()]);
            $branch->update(['platform_licence_token' => $this->sign(array_replace($claims, ['sub' => $code, 'store_id' => $platformId,
                'entitlements' => ['channels' => ['mobile' => $mobile], 'sections' => $sections]]))]);

            return $branch;
        };
        $second = $make('STR-SECOND', 43, ['masters' => 'all', 'sales' => 'all']);
        $noMobile = $make('STR-NOMOBILE', 44, ['masters' => 'all'], false);
        $salesOnly = $make('STR-SALESONLY', 45, ['sales' => 'all']);
        foreach ([$store, $second, $noMobile, $salesOnly] as $branch) {
            DB::table('products')->insert(['name' => "Item of {$branch->code}", 'code' => "P-{$branch->code}",
                'company_id' => $branch->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        $user->update(['role' => 'admin', 'store_id' => null, 'email' => $activation->tenant_admin_email, 'module_permissions' => null]);
        $this->clientSession($user->fresh());

        $names = collect($this->getJson('/api/products?limit=50')->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['Item of STR-MOBILE', 'Item of STR-SECOND'], $names);

        $this->postJson('/api/sizes', ['name' => 'Where?'])->assertStatus(422)->assertJsonPath('code', 'STORE_SELECTION_REQUIRED');
        $this->withHeader('X-Store-Id', (string) $second->id)->postJson('/api/sizes', ['name' => 'Here'])->assertCreated();
    }

    public function test_all_stores_is_refused_when_no_store_allows_the_screen(): void
    {
        [$user, $store, $claims, $activation] = $this->fixture();
        $salesOnly = ['channels' => ['mobile' => true], 'sections' => ['sales' => 'all']];
        $store->update(['platform_licence_token' => $this->sign(array_replace($claims, ['entitlements' => $salesOnly]))]);
        $other = Store::create(['name' => 'Sales branch', 'code' => 'STR-SALES', 'is_active' => true,
            'platform_company_code' => $activation->company_code, 'platform_store_id' => 43, 'activated_at' => now()]);
        $other->update(['platform_licence_token' => $this->sign(array_replace($claims, ['sub' => 'STR-SALES', 'store_id' => 43, 'entitlements' => $salesOnly]))]);
        $user->update(['role' => 'admin', 'store_id' => null, 'email' => $activation->tenant_admin_email, 'module_permissions' => null]);
        $this->clientSession($user->fresh());
        $this->getJson('/api/products')->assertForbidden()->assertJsonPath('code', 'MODULE_ACCESS_DENIED');
    }

    public function test_mobile_only_login_preserves_its_channel_after_password_change(): void
    {
        [$user] = $this->fixture();
        $user->update(['web_access' => false, 'password' => 'InitialPassword123']);
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'InitialPassword123'])->assertForbidden();
        $response = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'InitialPassword123', 'client' => 'mobile'])->assertOk();
        $this->withToken($response->json('data.token'));
        $changed = $this->postJson('/api/auth/change-password', ['currentPassword' => 'InitialPassword123', 'newPassword' => 'ChangedPassword123'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($changed->json('data.token'))->getJson('/api/auth/me')->assertJsonPath('data.auth_client', 'mobile');
    }
}
