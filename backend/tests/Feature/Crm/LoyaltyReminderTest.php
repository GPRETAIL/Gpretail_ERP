<?php

namespace Tests\Feature\Crm;

use App\Models\Customer;
use App\Services\Crm\LoyaltyExpiry;
use App\Services\Messaging\MessageGateway;
use App\Services\Messaging\MessagingSettings;
use App\Services\Sales\BusinessDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

class LoyaltyReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_refused_reminder_is_told_made_up_and_never_sent_twice(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        $store = $fixture['store']->id;
        Sanctum::actingAs($fixture['user']);
        $customer = Customer::create(['store_id' => $store, 'code' => 'L1', 'name' => 'Meena', 'phone' => '9876543210']);
        $this->postJson('/api/loyalty/adjust', ['customer_id' => $customer->id, 'points' => 100, 'reason' => 'Opening'])->assertOk();
        DB::table('loyalty_transactions')->update(['expires_at' => BusinessDate::today()->addDays(5)->toDateString()]); // Missed two nights.
        app(MessagingSettings::class)->save($store, 'sms', ['enabled' => true, 'auth_key' => 'fake-key-0000001', 'otp_template_id' => 'T', 'reminder_template_id' => 'R']);
        Http::fakeSequence()->push(['type' => 'error', 'message' => 'Template not approved'])->push(['type' => 'success']);

        $this->assertSame([0, 1], array_values(array_slice(app(LoyaltyExpiry::class)->run($store), 2)));
        $bell = DB::table('app_notifications')->where('type', 'LOYALTY_REMINDER_FAILED')->where('user_id', $fixture['user']->id)->sole();
        $this->assertStringContainsString('Template not approved', $bell->message);
        $this->assertSame([1, 0], array_values(array_slice(app(LoyaltyExpiry::class)->run($store), 2)));
        $this->assertSame([0, 0], array_values(array_slice(app(LoyaltyExpiry::class)->run($store), 2)));
        Http::assertSentCount(2);
    }

    public function test_emails_go_out_from_the_stores_own_address(): void
    {
        $store = PosPerformanceFixture::create(1)['store']->id;
        app(MessagingSettings::class)->save($store, 'email', ['enabled' => true, 'smtp_host' => 'smtp.invalid', 'smtp_username' => 'shop@example.test', 'from_address' => 'shop@example.test']);
        $from = [];
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$from) {
            $from[] = $event->message->getFrom()[0]->getAddress();

            return false; // Nothing leaves this test.
        });
        $gateway = app(MessageGateway::class);
        $this->assertTrue($gateway->sendReminder($store, 'email', 'a@example.test', ['name' => 'A', 'points' => 1, 'date' => 'x', 'store' => 'Shop'])['ok']);
        $this->assertTrue($gateway->sendOtp($store, 'email', 'a@example.test', ['otp' => '123456', 'store' => 'Shop'])['ok']);
        $this->assertSame(['shop@example.test', 'shop@example.test'], $from);
    }
}
