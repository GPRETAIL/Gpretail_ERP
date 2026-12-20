<?php

namespace Tests\Feature\Settings;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserListLoginStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_user_list_shows_who_is_signed_in(): void
    {
        $store = Store::create(['name' => 'Main', 'code' => 'LOG-'.Str::random(8)]);
        $make = fn (string $name) => User::factory()->create(['name' => $name, 'username' => Str::slug($name).'-'.Str::random(5), 'role' => 'user', 'store_id' => $store->id, 'is_active' => true]);
        $admin = User::factory()->create(['username' => 'owner-'.Str::random(5), 'role' => 'admin', 'store_id' => $store->id, 'is_active' => true]);
        $signedIn = $make('Signed In');
        $signedIn->createToken('web-token', ['client:web']);
        $onPhone = $make('On Phone');
        $onPhone->createToken('mobile-token', ['client:mobile']);
        $idle = $make('Idle Web');
        $idle->createToken('web-token', ['client:web'])->accessToken->forceFill(['last_used_at' => now()->subMinutes((int) config('sanctum.web_idle_minutes') + 5)])->save();
        $make('Never');

        Sanctum::actingAs($admin);
        foreach (['/api/user-access', '/api/user-access?limit=500'] as $url) {
            $status = collect($this->getJson($url)->assertOk()->json('data'))->pluck('login_status', 'name');
            $this->assertSame('logged_in', $status['Signed In'], $url);
            $this->assertSame('logged_in', $status['On Phone'], $url);
            $this->assertSame('logged_out', $status['Idle Web'], $url);
            $this->assertSame('logged_out', $status['Never'], $url);
        }
    }
}
