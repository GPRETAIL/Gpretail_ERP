<?php

namespace Tests\Feature\Platform;

use App\Exceptions\ApprovalRequiredException;
use App\Models\ApprovalRequest;
use App\Models\Customer;
use App\Models\StoreLocalNode;
use App\Models\SyncOutboxEvent;
use App\Models\User;
use App\Services\Approvals\ApprovalService;
use App\Services\Messaging\MessagingSettings;
use App\Services\Sales\BusinessDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/**
 * What a shop's own server did, done again on the cloud from the queue: bills that needed an approval or the customer's
 * OTP must arrive, no message may go out a second time, and no password, PIN or key may lie readable in the queue.
 */
class SyncReplayApprovalsTest extends TestCase
{
    use RefreshDatabase;

    private const NODE = ['X-Sync-Replay' => '1', 'X-Tenant-Key' => 'tenant-abc', 'X-Sync-Token' => 'token-xyz'];

    private array $fixture;

    private int $store;

    private Customer $customer;

    private User $cashier;

    private User $supervisor;

    /** @var list<string> every message the provider was asked to send */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->fixture = PosPerformanceFixture::create(1);
        $this->store = $this->fixture['store']->id;
        DB::table('stores')->where('id', $this->store)->update(['loyalty_point_value' => 100, 'loyalty_redeem_value' => 1,
            'loyalty_redeem_min_points' => 10, 'loyalty_max_redeem_percent' => 50, 'loyalty_otp_required' => true]);
        $this->customer = Customer::create(['store_id' => $this->store, 'code' => 'LOY-1', 'name' => 'Meena', 'phone' => '9876543210']);
        $user = fn (string $name, string $role) => User::create(['name' => ucfirst($name), 'username' => $name, 'email' => "$name@example.test",
            'password' => 'temporary-test-only', 'role' => $role, 'store_id' => $this->store, 'is_active' => true]);
        $this->cashier = $user('till-cashier', 'cashier');
        $this->supervisor = $user('floor-lead', 'supervisor');
        $this->supervisor->forceFill(['approval_pin_hash' => Hash::make('4321')])->save();
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $this->messages[] = (string) ($request['recipients'][0]['otp'] ?? 'reminder');

            return Http::response(['type' => 'success']);
        });
        Sanctum::actingAs($this->fixture['user']);
        $this->postJson('/api/loyalty/adjust', ['customer_id' => $this->customer->id, 'points' => 100, 'reason' => 'Opening'])->assertOk();
        $this->putJson('/api/approvals/limits', ['enabled' => true, 'limits' => []])->assertOk();
        app(MessagingSettings::class)->save($this->store, 'sms', ['enabled' => true, 'auth_key' => 'fake-key-0000001', 'otp_template_id' => 'TPL1', 'reminder_template_id' => 'REM1']);
        StoreLocalNode::create(['store_id' => $this->store, 'tenant_key' => 'tenant-abc', 'sync_token' => 'token-xyz', 'enabled' => true]);
    }

    private function sale(float $price, array $extra = []): array
    {
        return ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'items' => [[...$this->fixture['items'][0], 'price' => $price]], ...$extra];
    }

    /** Runs $work as the shop's own server, takes its queue as it would be sent, and undoes the work: the cloud still has the same starting data. */
    private function queueOf(callable $work): array
    {
        config(['sync.node_role' => 'local']);
        DB::beginTransaction();
        $work();
        $events = SyncOutboxEvent::orderBy('id')->get()->map(fn (SyncOutboxEvent $e) => [...$e->only(['method', 'path', 'actor_username']), 'payload' => $e->forReplay()])->all();
        DB::rollBack();
        config(['sync.node_role' => 'cloud']);
        $this->messages = [];

        return $events;
    }

    private function replay(array $event)
    {
        return $this->withHeaders([...self::NODE, 'X-Company-Scope-Id' => (string) $this->store, 'X-Sync-Actor' => (string) $event['actor_username']])
            ->json($event['method'], '/api'.$event['path'], $event['payload']);
    }

    private function pinApprovedBill(): array
    {
        return $this->queueOf(function () {
            Sanctum::actingAs($this->cashier);
            $token = $this->postJson('/api/approvals/pin-approve', ['action' => 'pos_discount', 'requested_percent' => 10, 'reason_code' => 'loyal_customer',
                'approver' => 'floor-lead', 'pin' => '4321'])->assertOk()->json('data.token');
            $this->postJson('/api/pos-sales', $this->sale(90, ['cashAmount' => 90, 'approvalToken' => $token]))->assertCreated();
        });
    }

    public function test_a_bill_with_an_approved_discount_arrives_with_who_approved_it(): void
    {
        $events = $this->pinApprovedBill();
        $this->assertSame(['/approvals/pin-approve', '/pos-sales'], array_column($events, 'path'));

        foreach ($events as $event) {
            $this->assertTrue($this->replay($event)->isSuccessful(), $event['path']);
        }

        $bill = DB::table('pos_sales')->sole();
        $approval = ApprovalRequest::where('pos_sale_id', $bill->id)->sole();
        $this->assertSame(['used', $this->supervisor->id, $this->cashier->id, 10.0, 'pin'],
            [$approval->status, $approval->decided_by, $approval->requested_by, $approval->approved_percent, $approval->channel]);
    }

    public function test_the_approval_is_kept_with_the_bill_even_when_it_never_arrived_itself(): void
    {
        $bill = $this->pinApprovedBill()[1];

        $this->replay($bill)->assertCreated();

        $approval = ApprovalRequest::sole();
        $this->assertSame(['used', $this->supervisor->id, 'loyal_customer'], [$approval->status, $approval->decided_by, $approval->reason_code]);
        $this->assertSame((int) DB::table('pos_sales')->value('id'), (int) $approval->pos_sale_id);
    }

    public function test_an_approval_lower_than_the_bill_is_still_refused_in_a_copy(): void
    {
        $bill = $this->pinApprovedBill()[1];
        $bill['payload']['items'][0]['price'] = 50;

        $this->replay($bill)->assertStatus(428);
        $this->assertDatabaseCount('pos_sales', 0);
    }

    public function test_an_ordinary_request_with_the_same_body_is_refused(): void
    {
        $bill = $this->pinApprovedBill()[1];
        $this->assertNotEmpty($bill['payload']['_syncApprovals']);
        Sanctum::actingAs($this->cashier);
        $store = ['X-Company-Scope-Id' => (string) $this->store];

        $this->withHeaders($store)->postJson('/api/pos-sales', $bill['payload'])->assertUnprocessable();
        $this->withHeaders([...$store, 'X-Sync-Replay' => '1'])->postJson('/api/pos-sales', $bill['payload'])->assertUnprocessable();
        $this->withHeaders([...$store, ...self::NODE, 'X-Sync-Token' => 'wrong'])->postJson('/api/pos-sales', $bill['payload'])->assertUnprocessable();
        $this->withHeaders($store)->postJson('/api/pos-sales', array_diff_key($bill['payload'], ['approvalToken' => 1]))->assertStatus(428);
        $this->assertDatabaseCount('pos_sales', 0);
        $this->assertDatabaseCount('approval_requests', 0);
    }

    public function test_refunds_credit_and_reprints_skip_only_the_token_and_only_in_a_copy(): void
    {
        $approvals = app(ApprovalService::class);
        $calls = [
            fn () => $approvals->authorizeRefund($this->cashier, $this->store, 500, true, null),
            fn () => $approvals->authorizeCredit($this->cashier, $this->store, 500, null),
            fn () => $approvals->authorizeReprint($this->cashier, $this->store, [], null),
        ];
        foreach ($calls as $call) {
            request()->attributes->remove('authenticated_sync_replay');
            try {
                $call();
                $this->fail('An ordinary request needs an approval.');
            } catch (ApprovalRequiredException) {
            }
            request()->attributes->set('authenticated_sync_replay', true);
            $this->assertNull($call());
        }
        request()->attributes->remove('authenticated_sync_replay');
    }

    public function test_a_bill_paid_with_points_arrives_and_the_customer_gets_one_otp(): void
    {
        $events = $this->queueOf(function () {
            Sanctum::actingAs($this->cashier);
            $otp = $this->postJson('/api/loyalty-redeem/otp', ['customer_id' => $this->customer->id, 'points' => 50, 'amount' => 200])->assertOk()->json('data');
            $token = $this->postJson("/api/loyalty-redeem/otp/{$otp['otp_id']}/verify", ['code' => end($this->messages)])->assertOk()->json('data.token');
            $this->postJson('/api/pos-sales', $this->sale(200, ['customerId' => $this->customer->id, 'cashAmount' => 150, 'loyaltyRedeem' => ['points' => 50, 'otpToken' => $token]]))->assertCreated();
        });
        $this->assertSame(['/pos-sales'], array_column($events, 'path'), 'the OTP belongs to the server that sent it');

        $this->replay($events[0])->assertCreated();

        $this->assertSame([], $this->messages);
        $this->assertSame(51, (int) $this->customer->fresh()->loyalty_points);
        $this->assertDatabaseHas('loyalty_otps', ['customer_id' => $this->customer->id, 'channel' => 'sms', 'points' => 50, 'pos_sale_id' => DB::table('pos_sales')->value('id')]);
    }

    public function test_test_messages_and_reports_sent_by_hand_are_not_done_again(): void
    {
        $events = $this->queueOf(function () {
            Sanctum::actingAs($this->fixture['user']);
            $this->postJson('/api/messaging-settings/sms/test', ['to' => '9876543210'])->assertOk();
        });
        $this->assertSame([], $events);

        // A server that still queues them: answered as done, so it is not tried again, and nothing goes out.
        foreach (['/messaging-settings/sms/test', '/report-schedules/1/send-now', '/loyalty-redeem/otp'] as $path) {
            $this->replay(['method' => 'POST', 'path' => $path, 'actor_username' => $this->fixture['user']->username, 'payload' => ['to' => '9876543210']])->assertOk();
        }
        $this->assertSame([], $this->messages);
    }

    public function test_the_expiry_job_is_copied_but_its_reminders_are_not(): void
    {
        DB::table('loyalty_transactions')->update(['expires_at' => BusinessDate::today()->addDays(7)->toDateString()]);
        $sentByShop = 0;
        $events = $this->queueOf(function () use (&$sentByShop) {
            Sanctum::actingAs($this->fixture['user']);
            $this->postJson('/api/loyalty/expire')->assertOk()->assertJsonPath('data.reminded', 1);
            $sentByShop = count($this->messages);
        });
        $this->assertSame(1, $sentByShop);

        $this->replay($events[0])->assertOk()->assertJsonPath('data.reminded', 0);
        $this->assertSame([], $this->messages);

        // The shop gives up its own server the same day: the cloud does the job, and knows the customer was reminded.
        StoreLocalNode::query()->update(['enabled' => false]);
        $this->artisan('loyalty:expire')->assertOk();
        $this->assertSame([], $this->messages);
    }

    public function test_the_queue_holds_no_readable_password_pin_or_key(): void
    {
        config(['sync.node_role' => 'local']);
        $this->supervisor->forceFill(['password' => 'sign-in-password-1'])->save();
        Sanctum::actingAs($this->supervisor);
        $this->putJson('/api/approvals/pin', ['pin' => '86420', 'currentPassword' => 'sign-in-password-1'])->assertOk();
        Sanctum::actingAs($this->fixture['user']);
        $this->putJson('/api/messaging-settings/sms', ['enabled' => true, 'auth_key' => 'NEW-MESSAGE-KEY-1', 'otp_template_id' => 'TPL1'])->assertOk();

        [$pin, $key] = SyncOutboxEvent::orderBy('id')->get()->all();
        $raw = DB::table('sync_outbox')->pluck('payload')->implode(' ');
        foreach (['86420', 'sign-in-password-1', 'NEW-MESSAGE-KEY-1'] as $secret) {
            $this->assertFalse(str_contains($raw, $secret), 'a secret is readable in the queue');
        }
        $this->assertSame(['approval_pin_hash'], array_keys($pin->payload), 'neither the PIN nor the password is queued, encrypted or not');

        // The new PIN works on the other server, and so does the key.
        $sent = [...$pin->only(['method', 'path', 'actor_username']), 'payload' => $pin->forReplay()];
        $this->supervisor->forceFill(['approval_pin_hash' => Hash::make('0000')])->save();
        $this->replay($sent)->assertOk();
        $this->assertTrue(Hash::check('86420', $this->supervisor->fresh()->approval_pin_hash));
        $this->assertTrue($key->forReplay()['auth_key'] === 'NEW-MESSAGE-KEY-1');

        // Once sent, the key is gone too.
        $key->markSent();
        $this->assertArrayNotHasKey('auth_key', $key->fresh()->payload);
        $this->assertSame('TPL1', $key->fresh()->payload['otp_template_id']);
    }

    public function test_an_ordinary_request_cannot_set_a_pin_by_its_hash(): void
    {
        Sanctum::actingAs($this->supervisor);
        $this->withHeaders(['X-Sync-Replay' => '1', 'X-Company-Scope-Id' => (string) $this->store])
            ->putJson('/api/approvals/pin', ['approval_pin_hash' => Hash::make('1111')])->assertUnprocessable();
        $this->assertTrue(Hash::check('4321', $this->supervisor->fresh()->approval_pin_hash));
    }

    public function test_retry_answers_with_the_id_and_status_only(): void
    {
        $event = SyncOutboxEvent::create(['store_id' => $this->store, 'method' => 'PUT', 'path' => '/messaging-settings/sms', 'payload' => ['auth_key' => 'KEY-IN-QUEUE'],
            'headers' => [], 'idempotency_key' => 'k1', 'status' => 'failed', 'attempts' => 5]);
        Sanctum::actingAs($this->fixture['user']);

        $this->withHeaders(['X-Company-Scope-Id' => (string) $this->store])->postJson("/api/sync/outbox/{$event->id}/retry")
            ->assertOk()->assertExactJson(['success' => true, 'data' => ['id' => $event->id, 'status' => 'pending']]);
        $this->assertSame(0, $event->fresh()->attempts);
    }

    public function test_old_rows_are_cleaned_once_and_the_waiting_ones_can_still_be_sent(): void
    {
        $row = fn (string $path, string $status, array $payload) => DB::table('sync_outbox')->insertGetId(['store_id' => $this->store, 'method' => 'PUT', 'path' => $path,
            'payload' => json_encode($payload), 'headers' => '[]', 'idempotency_key' => (string) Str::uuid(), 'status' => $status, 'actor_username' => 'floor-lead',
            'created_at' => now(), 'updated_at' => now()]);
        $sent = $row('/messaging-settings/sms', 'acked', ['enabled' => true, 'auth_key' => 'OLD-KEY-1']);
        $waiting = $row('/messaging-settings/sms', 'pending', ['enabled' => true, 'auth_key' => 'OLD-KEY-2']);
        $pin = $row('/approvals/pin', 'failed', ['pin' => '86420', 'currentPassword' => 'old-password-1']);
        $this->assertSame('OLD-KEY-2', SyncOutboxEvent::find($waiting)->forReplay()['auth_key'], 'a plain row is read before it is cleaned');

        $migration = require database_path('migrations/2026_12_25_160000_encrypt_payloads_in_sync_outbox_table.php');
        $migration->up();
        $once = DB::table('sync_outbox')->pluck('payload', 'id')->all();
        $migration->up();

        $this->assertSame($once, DB::table('sync_outbox')->pluck('payload', 'id')->all(), 'the second run changes nothing');
        foreach (['OLD-KEY-1', 'OLD-KEY-2', '86420', 'old-password-1'] as $secret) {
            $this->assertFalse(str_contains(implode(' ', $once), $secret), 'a secret is still readable');
        }
        $this->assertSame(['enabled' => true], SyncOutboxEvent::find($sent)->payload);
        $this->assertSame('OLD-KEY-2', SyncOutboxEvent::find($waiting)->forReplay()['auth_key']);
        $this->assertSame(['approval_pin_hash' => $this->supervisor->approval_pin_hash], SyncOutboxEvent::find($pin)->payload);

        $migration->down();
        $this->assertSame('OLD-KEY-2', json_decode(DB::table('sync_outbox')->where('id', $waiting)->value('payload'), true)['auth_key']);
    }
}
