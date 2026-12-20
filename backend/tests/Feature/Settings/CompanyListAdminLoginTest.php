<?php

namespace Tests\Feature\Settings;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompanyListAdminLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_company_list_shows_and_signs_out_the_store_administrator(): void
    {
        $store = Store::create(['name' => 'Main', 'code' => 'CMP-'.Str::random(8), 'is_active' => true]);
        $admin = User::factory()->create(['username' => 'admin-'.Str::random(5), 'role' => 'admin', 'store_id' => $store->id, 'is_active' => true]);
        $admin->createToken('web-token', ['client:web']);
        // A user whose id equals the store's id must not be the one signed out.
        $bystander = User::find($store->id) ?? User::factory()->create(['username' => 'other-'.Str::random(5), 'role' => 'user', 'store_id' => $store->id]);
        if ($bystander->is($admin)) {
            $bystander = User::factory()->create(['username' => 'other-'.Str::random(5), 'role' => 'user', 'store_id' => $store->id]);
        }
        $bystander->createToken('web-token', ['client:web']);

        Sanctum::actingAs($admin);
        $row = collect($this->getJson('/api/companies?includeInactive=true')->assertOk()->json('data'))->firstWhere('id', $store->id);
        $this->assertSame($admin->id, $row['admin_user']['id']);
        $this->assertSame('logged_in', $row['admin_user']['login_status']);

        $this->postJson('/api/companies/'.$store->id.'/force-logout')->assertOk();
        $this->assertSame(0, $admin->tokens()->count());
        $this->assertSame(1, $bystander->tokens()->count());
    }
}
