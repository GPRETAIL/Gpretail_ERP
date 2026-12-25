<?php

namespace Tests\Feature\Security;

use App\Models\PlatformActivation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Wrong passwords and approval PINs lock that account, not only the address they came from. */
class BruteForceProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_wrong_passwords_lock_the_account_from_that_address_and_cap_it_overall(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        User::create(['name' => 'TEMP Guess Target', 'username' => 'guess-target', 'email' => 'target@example.test', 'password' => 'Right-pass-123',
            'role' => 'cashier', 'store_id' => $fixture['store']->id, 'is_active' => true]);
        $from = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip]);

        for ($i = 0; $i < 8; $i++) {
            $from('10.0.0.1')->postJson('/api/auth/login', ['username' => 'guess-target', 'password' => "wrong-$i"])->assertUnauthorized();
        }
        // Locked from that address, even with the right password, and the message says for how long.
        $from('10.0.0.1')->postJson('/api/auth/login', ['username' => 'GUESS-TARGET', 'password' => 'Right-pass-123'])
            ->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('message', fn ($message) => str_contains($message, 'Try again in'));
        // The owner signing in from elsewhere is not locked out by that run.
        $this->assertNotSame(429, $from('10.0.0.2')->postJson('/api/auth/login', ['username' => 'guess-target', 'password' => 'Right-pass-123'])->status());

        // Spread over many addresses, the hourly cap per account still stops it.
        for ($i = 0; $i < 30; $i++) {
            $from('10.1.0.'.($i % 25))->postJson('/api/auth/login', ['username' => 'guess-target', 'password' => "spread-$i"]);
        }
        $from('10.2.0.1')->postJson('/api/auth/login', ['username' => 'guess-target', 'password' => 'Right-pass-123'])->assertStatus(429);
    }

    public function test_wrong_approval_pins_lock_that_approver_across_cashier_logins(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        $store = $fixture['store']->id;
        $make = fn (string $role, ?string $pin = null) => User::create(['name' => "TEMP $role", 'username' => "temp-$role", 'email' => "$role@example.test",
            'password' => 'temporary-test-only', 'role' => $role, 'store_id' => $store, 'is_active' => true, 'approval_pin_hash' => $pin ? Hash::make($pin) : null]);
        $supervisor = $make('supervisor', '4321');
        $cashiers = [$make('cashier'), $make('sales')];
        $request = ['action' => 'pos_discount', 'requested_percent' => 5, 'reason_code' => 'damaged_item', 'approver' => $supervisor->username];

        foreach (range(0, 4) as $guess) {
            Sanctum::actingAs($cashiers[$guess % 2]); // Switching cashier logins doesn't reset the count.
            $this->postJson('/api/approvals/pin-approve', [...$request, 'pin' => sprintf('%04d', $guess)])->assertUnprocessable();
        }
        $this->postJson('/api/approvals/pin-approve', [...$request, 'pin' => '4321'])->assertStatus(429)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'PINs for this approver'));
    }

    public function test_another_spelling_of_the_same_person_shares_the_lock(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        $person = User::create(['name' => 'TEMP Boss', 'username' => 'boss', 'email' => 'boss@example.test', 'password' => 'Right-pass-123',
            'role' => 'manager', 'store_id' => $fixture['store']->id, 'is_active' => true, 'approval_pin_hash' => Hash::make('4321')]);
        PlatformActivation::create(['company_code' => 'CMP-LOCK', 'activated' => true, 'status' => 'active']);
        // An unknown name answers and locks exactly like a real one.
        foreach (['10.0.0.2' => 'nobody', '10.0.0.1' => 'boss'] as $ip => $name) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip]); // each its own address: the general limit per address is another rule
            for ($i = 0; $i < 8; $i++) {
                $this->postJson('/api/auth/login', ['username' => $name, 'password' => "wrong-$i"])->assertUnauthorized()->assertJsonPath('message', 'Invalid username or password.');
            }
            $this->postJson('/api/auth/login', ['username' => $name, 'password' => 'x'])->assertStatus(429)
                ->assertJsonPath('message', fn ($message) => str_contains($message, 'sign-in attempts for this account'));
        }
        $this->postJson('/api/auth/login', ['username' => 'BOSS@example.test', 'password' => 'Right-pass-123'])->assertStatus(429)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'sign-in attempts for this account'));

        PlatformActivation::query()->delete(); // only the sign-in above needs an activated installation
        Sanctum::actingAs(User::create(['name' => 'TEMP Till', 'username' => 'till', 'email' => 'till@example.test', 'password' => 'temporary-test-only',
            'role' => 'cashier', 'store_id' => $fixture['store']->id, 'is_active' => true]));
        $request = ['action' => 'pos_discount', 'requested_percent' => 5, 'reason_code' => 'damaged_item'];
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/approvals/pin-approve', [...$request, 'approver' => $person->username, 'pin' => "000$i"])->assertUnprocessable()
                ->assertJsonPath('message', 'Approver or PIN is incorrect.');
        }
        $this->postJson('/api/approvals/pin-approve', [...$request, 'approver' => $person->email, 'pin' => '4321'])->assertStatus(429)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'PINs for this approver'));
    }
}
