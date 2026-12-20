<?php

namespace Tests\Feature\Platform;

use App\Models\PlatformActivation;
use App\Models\Store;
use App\Models\User;
use App\Services\Notifications\NotificationInbox;
use App\Services\Platform\PlatformNotificationSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['success' => false], 503)]);
    }

    private function fixture(): array
    {
        $activation = PlatformActivation::create(['company_code' => 'CMP-NOTIFY', 'activated' => true, 'sync_token' => 'sync-only', 'status' => 'active', 'tenant_admin_email' => 'owner@example.test', 'deployment_id' => (string) Str::uuid()]);
        $owner = User::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test', 'password' => 'Welcome123', 'role' => 'admin', 'platform_company_code' => 'CMP-NOTIFY']);

        return [$activation, $owner];
    }

    private function message(array $changes = []): array
    {
        return array_merge(['sequence' => 1, 'uuid' => (string) Str::uuid(), 'revision' => 1, 'active' => true, 'company_code' => 'CMP-NOTIFY', 'audience' => 'admins', 'category' => 'subscription', 'priority' => 'high', 'title' => 'Renewal', 'message' => 'Review your subscription', 'action' => 'subscription', 'expires_at' => now()->addDays(3)->toIso8601String(), 'created_at' => now()->toIso8601String()], $changes);
    }

    public function test_admin_payment_message_stays_in_inbox_but_is_not_an_operational_task(): void
    {
        [$activation, $owner] = $this->fixture();
        DB::table('app_notifications')->insert(['type' => 'PLATFORM_SERVICE', 'title' => 'PAYMENT DUE',
            'message' => 'A manually authored Admin message', 'platform_message_uuid' => (string) Str::uuid(),
            'platform_company_code' => $activation->company_code, 'audience' => 'admins', 'category' => 'service',
            'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($owner);
        $inbox = collect($this->getJson('/api/notifications')->assertOk()->json('data'));
        $this->assertTrue($inbox->contains('title', 'PAYMENT DUE'));
        $tasks = collect($this->getJson('/api/notifications?action_required=1')->assertOk()->json('data'));
        $this->assertFalse($tasks->contains('title', 'PAYMENT DUE'));
    }

    public function test_import_is_durable_idempotent_and_advances_only_after_validation(): void
    {
        [$activation,$owner] = $this->fixture();
        config(['platform.base_url' => 'https://admin.example.test']);
        $message = $this->message();
        Http::swap(new Factory);
        Http::fake(['*/notifications/ack' => Http::response(['success' => true]), '*/notifications*' => Http::response(['success' => true, 'data' => ['messages' => [$message], 'cursor' => 1]])]);
        $service = app(PlatformNotificationSync::class);
        $this->assertTrue($service->sync()['ok']);
        $this->assertDatabaseHas('app_notifications', ['platform_message_uuid' => $message['uuid'], 'title' => 'Renewal']);
        $this->assertTrue(app(NotificationInbox::class)->visible($owner)->exists());
        Http::swap(new Factory);
        Http::fake(['*/notifications/ack' => Http::response(['success' => true]), '*/notifications*' => Http::response(['success' => true, 'data' => ['messages' => [], 'cursor' => 1]])]);
        $this->assertTrue($service->sync()['ok']);
        $this->assertDatabaseCount('app_notifications', 1);
        Http::swap(new Factory);
        Http::fake(['*/notifications*' => Http::response(['success' => true, 'data' => ['messages' => [$this->message(['sequence' => 2, 'company_code' => 'CMP-OTHER'])], 'cursor' => 2]])]);
        $this->assertFalse($service->sync()['ok']);
        $this->assertSame(1, (int) DB::table('platform_notification_syncs')->value('cursor'));
    }

    public function test_company_notices_need_no_store_and_read_receipts_are_per_user(): void
    {
        [$activation,$owner] = $this->fixture();
        $id = DB::table('app_notifications')->insertGetId(['type' => 'PLATFORM_SERVICE', 'title' => 'Notice', 'platform_message_uuid' => (string) Str::uuid(), 'platform_company_code' => $activation->company_code, 'audience' => 'all', 'category' => 'service', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $second = User::create(['name' => 'Second', 'username' => 'second', 'email' => 'second@example.test', 'password' => 'Welcome123', 'role' => 'user', 'platform_company_code' => $activation->company_code]);
        Sanctum::actingAs($owner);
        $this->getJson('/api/notifications')->assertOk();
        $this->postJson('/api/notifications/'.$id.'/read')->assertOk();
        $inbox = app(NotificationInbox::class);
        $this->assertSame(0, $inbox->unread($owner)->count());
        $this->assertSame(1, $inbox->unread($second)->count());
        $this->assertNull(DB::table('app_notifications')->where('id', $id)->value('read_at'));
    }

    public function test_targets_expiry_and_marketing_consent_are_enforced(): void
    {
        [$activation,$owner] = $this->fixture();
        $store = Store::create(['name' => 'Store', 'code' => 'STR-1', 'platform_company_code' => 'CMP-NOTIFY', 'platform_store_id' => 22]);
        $user = User::create(['name' => 'Staff', 'username' => 'staff', 'email' => 'staff@example.test', 'password' => 'Welcome123', 'role' => 'user', 'platform_company_code' => 'CMP-NOTIFY', 'store_id' => $store->id]);
        foreach ([
            ['title' => 'Visible', 'audience' => 'all', 'platform_store_id' => 22], ['title' => 'Other store', 'audience' => 'all', 'platform_store_id' => 33],
            ['title' => 'Billing', 'audience' => 'admins'], ['title' => 'Wrong company', 'audience' => 'all', 'platform_company_code' => 'CMP-OTHER'],
            ['title' => 'Expired', 'audience' => 'all', 'expires_at' => now()->subMinute()], ['title' => 'Offer', 'audience' => 'admins', 'category' => 'offer'],
        ] as $change) {
            DB::table('app_notifications')->insert(array_merge(['type' => 'PLATFORM_SERVICE', 'title' => 'Base', 'platform_message_uuid' => (string) Str::uuid(), 'platform_company_code' => 'CMP-NOTIFY', 'category' => 'service', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()], $change));
        }
        $inbox = app(NotificationInbox::class);
        $this->assertSame(['Visible'], $inbox->visible($user)->pluck('title')->all());
        $this->assertNotContains('Offer', $inbox->visible($owner)->pluck('title')->all());
        DB::table('notification_preferences')->insert(['user_id' => $owner->id, 'marketing' => true]);
        $this->assertContains('Offer', $inbox->visible($owner)->pluck('title')->all());
    }

    public function test_banner_request_recovers_without_scheduler_and_throttles_feed_checks(): void
    {
        [$activation,$owner] = $this->fixture();
        config(['platform.base_url' => 'https://admin.example.test']);
        $message = $this->message(['priority' => 'normal', 'category' => 'service']);
        Http::swap(new Factory);
        Http::fake(['*/notifications*' => Http::response(['success' => true, 'data' => ['messages' => [$message], 'cursor' => 1]])]);
        Sanctum::actingAs($owner);
        $this->getJson('/api/notifications/banners')->assertOk()->assertJsonPath('data.0.platform_message_uuid', $message['uuid']);
        $this->getJson('/api/notifications/banners')->assertOk();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('platform_notification_syncs', ['company_code' => $activation->company_code, 'cursor' => 1]);
    }

    public function test_closing_a_banner_is_personal_and_keeps_the_message_in_the_inbox(): void
    {
        [$activation,$owner] = $this->fixture();
        $message = $this->message(['category' => 'service']);
        $id = DB::table('app_notifications')->insertGetId(['type' => 'PLATFORM_SERVICE', 'title' => 'Service notice', 'platform_message_uuid' => $message['uuid'], 'platform_company_code' => $activation->company_code, 'audience' => 'all', 'category' => 'service', 'priority' => 'normal', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $other = User::create(['name' => 'Other', 'username' => 'banner-other', 'email' => 'other@example.test', 'password' => 'Welcome123', 'role' => 'admin', 'platform_company_code' => $activation->company_code]);
        Sanctum::actingAs($owner);
        $this->getJson('/api/notifications/banners')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/notifications/'.$id.'/read')->assertOk();
        $this->getJson('/api/notifications/banners')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(1, 'data');
        Sanctum::actingAs($other);
        $this->getJson('/api/notifications/banners')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_slow_gp_admin_is_retried_quietly_and_alerts_only_after_half_an_hour(): void
    {
        $this->fixture();
        config(['platform.base_url' => 'https://admin.example.test']);
        $up = false;
        Http::swap(new Factory); // Instead of setUp's catch-all 503.
        Http::fake(function () use (&$up) {
            if (! $up) {
                throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds');
            }

            return Http::response(['success' => true, 'data' => ['messages' => [], 'cursor' => 0]]);
        });

        $this->artisan('platform:notifications-sync')->assertSuccessful(); // A miss: retried next minute, no alert.
        $this->travel(31)->minutes();
        $this->artisan('platform:notifications-sync')->assertFailed();     // Still failing after 30 minutes: alert.

        $up = true;
        $this->artisan('platform:notifications-sync')->assertSuccessful();
        $up = false;
        $this->travel(31)->minutes();
        $this->artisan('platform:notifications-sync')->assertSuccessful(); // Recovered in between: a new miss starts over.
    }

    public function test_gp_admin_busy_while_it_deploys_is_a_warning_but_a_refused_token_is_an_error(): void
    {
        $this->fixture();
        config(['platform.base_url' => 'https://admin.example.test']);
        Exceptions::fake();
        Log::spy();

        // setUp's catch-all answer is a 503: GP Admin in maintenance mode during its deploy.
        $this->assertFalse(app(PlatformNotificationSync::class)->sync()['ok']);
        Exceptions::assertNothingReported();
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'HTTP 503'))->once();

        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['success' => false], 401)]);
        $this->assertFalse(app(PlatformNotificationSync::class)->sync()['ok']);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'Notification feed could not be reached or authorized.');
    }
}
