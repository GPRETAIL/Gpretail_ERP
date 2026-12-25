<?php

namespace Tests\Feature\Notifications;

use App\Models\Customer;
use App\Models\Notification;
use App\Models\Store;
use App\Models\User;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Guards the alert generators added to NotificationController -- each one scans for a
 * time-sensitive condition (credit limit breach, aging credit sale, cash register variance,
 * stale backup, etc.) and inserts a Notification the first time it's seen, deduped so
 * repeated bell-opens never insert duplicates. The two dedup shapes (ever-created vs
 * unread-only) are the riskiest part of this logic, so they're covered directly rather than
 * just asserting a notification exists.
 */
class NotificationControllerTest extends TestCase
{
    use RefreshDatabase;

    protected Store $store;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::create(['name' => 'Test Flagship Store', 'code' => 'STR-001']);
        $this->user = User::create([
            'name' => 'Test Admin',
            'username' => 'testadmin',
            'email' => 'admin@example.com',
            'password' => bcrypt('secret123'),
            'role' => 'admin',
            'store_id' => $this->store->id,
        ]);
        Sanctum::actingAs($this->user);
    }

    private function fetchNotifications()
    {
        return $this->getJson('/api/notifications');
    }

    public function test_alert_generation_is_throttled_but_read_receipts_remain_fresh_and_scope_isolated(): void
    {
        config(['notifications.alert_refresh_seconds' => 60]);
        Cache::partialMock()->shouldReceive('store')->with('file')->andReturn(new Repository(new ArrayStore));
        Customer::create(['store_id' => $this->store->id, 'name' => 'Over Limit', 'code' => 'CACHE-ONE', 'credit_limit' => 100, 'current_balance' => 200]);
        $before = $this->getJson('/api/notifications/unread-count')->assertOk()->json('data.count');
        $notification = Notification::where('type', 'CUSTOMER_CREDIT_LIMIT_EXCEEDED')->firstOrFail();
        $this->postJson('/api/notifications/'.$notification->id.'/read')->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('data.count', $before - 1);
        $this->assertFalse(collect(DB::getQueryLog())->contains(fn ($row) => str_contains($row['query'], 'from "customers"')));
        $this->travel(61)->seconds();
        DB::flushQueryLog();
        $this->getJson('/api/notifications/unread-count')->assertOk();
        $this->assertTrue(collect(DB::getQueryLog())->contains(fn ($row) => str_contains($row['query'], 'from "customers"')));
        $other = Store::create(['name' => 'Other', 'code' => 'CACHE-STORE']);
        $user = User::create(['name' => 'Other', 'username' => 'cache-other', 'email' => 'cache-other@example.test', 'password' => bcrypt('secret123'), 'role' => 'admin', 'store_id' => $other->id]);
        Customer::create(['store_id' => $other->id, 'name' => 'Other Limit', 'code' => 'CACHE-TWO', 'credit_limit' => 100, 'current_balance' => 200]);
        Sanctum::actingAs($user);
        $rows = collect($this->getJson('/api/notifications')->assertOk()->json('data'));
        $this->assertTrue($rows->contains(fn ($row) => $row['type'] === 'CUSTOMER_CREDIT_LIMIT_EXCEEDED' && $row['store_id'] === $other->id));
        $this->assertFalse($rows->contains('id', $notification->id));
        DB::disableQueryLog();
    }

    public function test_unread_filter_uses_personal_receipts_before_pagination_and_keeps_store_scope(): void
    {
        $unread = Notification::create(['store_id' => $this->store->id, 'type' => 'INFO', 'title' => 'Unread', 'message' => 'Test']);
        $read = Notification::create(['store_id' => $this->store->id, 'type' => 'INFO', 'title' => 'Read', 'message' => 'Test']);
        $legacyRead = Notification::create(['store_id' => $this->store->id, 'type' => 'INFO', 'title' => 'Legacy read', 'message' => 'Test', 'read_at' => now()]);
        $otherStore = Store::create(['name' => 'Other Store', 'code' => 'STR-OTHER']);
        Notification::create(['store_id' => $otherStore->id, 'type' => 'INFO', 'title' => 'Other store', 'message' => 'Private']);
        $otherUser = User::create(['name' => 'Colleague', 'username' => 'colleague', 'email' => 'colleague@example.com', 'password' => bcrypt('secret123'), 'role' => 'admin', 'store_id' => $this->store->id]);
        DB::table('notification_receipts')->insert([
            ['notification_id' => $read->id, 'user_id' => $this->user->id, 'read_at' => now()],
            ['notification_id' => $unread->id, 'user_id' => $otherUser->id, 'read_at' => now()],
        ]);

        $result = $this->getJson('/api/notifications?unread=1&page=1&limit=1')->assertOk();
        $result->assertJsonPath('data.0.id', $unread->id)->assertJsonPath('pagination.has_next', false);
        $this->assertCount(1, $result->json('data'));
        $all = collect($this->getJson('/api/notifications?unread=0')->assertOk()->json('data'));
        $this->assertTrue($all->contains('id', $read->id));
        $this->assertTrue($all->contains('id', $legacyRead->id));
        $this->getJson('/api/notifications?unread=invalid')->assertUnprocessable();
    }

    public function test_dashboard_tasks_exclude_admin_broadcasts_and_messages_without_actions(): void
    {
        $task = Notification::create(['store_id' => $this->store->id, 'type' => 'LOW_STOCK_ITEM',
            'title' => 'Reorder stock', 'message' => 'Low stock', 'link' => '/warehouse/stock-item']);
        Notification::create(['store_id' => $this->store->id, 'type' => 'INFO', 'title' => 'FYI', 'message' => 'Notice']);
        $broadcast = Notification::create(['store_id' => $this->store->id, 'type' => 'PLATFORM_SERVICE',
            'title' => 'PAYMENT DUE', 'message' => 'Admin message', 'link' => '/notifications']);
        DB::table('app_notifications')->where('id', $broadcast->id)->update(['platform_message_uuid' => (string) Str::uuid()]);
        $rows = collect($this->getJson('/api/notifications?action_required=1')->assertOk()->json('data'));
        $this->assertTrue($rows->contains('id', $task->id));
        $this->assertFalse($rows->contains('title', 'PAYMENT DUE'));
        $this->assertFalse($rows->contains('title', 'FYI'));
    }

    public function test_customer_over_credit_limit_creates_one_notification(): void
    {
        Customer::create(['store_id' => $this->store->id,
            'name' => 'Over Limit Co', 'code' => 'CUST-001',
            'credit_limit' => 10000, 'current_balance' => 15000,
        ]);

        $res = $this->fetchNotifications();
        $res->assertOk();

        $rows = collect($res->json('data'));
        $match = $rows->firstWhere('type', 'CUSTOMER_CREDIT_LIMIT_EXCEEDED');
        $this->assertNotNull($match, 'Expected a CUSTOMER_CREDIT_LIMIT_EXCEEDED notification');
        $this->assertStringContainsString('Over Limit Co', $match['message']);
    }

    public function test_customer_under_credit_limit_creates_no_notification(): void
    {
        Customer::create(['store_id' => $this->store->id,
            'name' => 'Fine Co', 'code' => 'CUST-002',
            'credit_limit' => 10000, 'current_balance' => 5000,
        ]);

        $res = $this->fetchNotifications();
        $res->assertOk();

        $rows = collect($res->json('data'));
        $this->assertNull($rows->firstWhere('type', 'CUSTOMER_CREDIT_LIMIT_EXCEEDED'));
    }

    public function test_credit_limit_alert_uses_unread_only_dedup_not_ever_created(): void
    {
        // Unread-only dedup: marking the notification read must allow a fresh one to be
        // generated on the next scan, since the customer could still be over-limit (or go
        // back over it later) -- unlike an ever-created dedup, which would never re-alert.
        $customer = Customer::create(['store_id' => $this->store->id,
            'name' => 'Repeat Offender', 'code' => 'CUST-003',
            'credit_limit' => 10000, 'current_balance' => 15000,
        ]);

        $this->fetchNotifications()->assertOk();
        $first = Notification::where('type', 'CUSTOMER_CREDIT_LIMIT_EXCEEDED')
            ->where('reference_id', $customer->id)->first();
        $this->assertNotNull($first);

        $first->update(['read_at' => now()]);

        $this->fetchNotifications()->assertOk();
        $countAfter = Notification::where('type', 'CUSTOMER_CREDIT_LIMIT_EXCEEDED')
            ->where('reference_id', $customer->id)->count();
        $this->assertSame(2, $countAfter, 'Expected a second notification once the first was marked read');
    }

    public function test_credit_sale_generates_due_soon_then_overdue_without_duplicating(): void
    {
        $customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Credit Buyer', 'code' => 'CUST-004']);

        DB::table('pos_sales')->insert([
            'store_id' => $this->store->id, 'user_id' => $this->user->id, 'customer_id' => $customer->id,
            'invoice_no' => 'INV-CREDIT-1', 'sale_date' => now()->subDays(10), 'grand_total' => 5000,
            'paid_amount' => 0, 'is_credit' => true, 'status' => 'COMPLETED',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // 10 days old: past the 7-day due-soon threshold, not yet the 30-day overdue one.
        $res = $this->fetchNotifications();
        $rows = collect($res->json('data'));
        $this->assertNotNull($rows->firstWhere('type', 'CREDIT_SALE_DUE_SOON'));
        $this->assertNull($rows->firstWhere('type', 'CREDIT_SALE_OVERDUE'));

        // Re-scanning (a second bell-open) must not insert a duplicate due-soon notification.
        $this->fetchNotifications()->assertOk();
        $this->assertSame(
            1,
            Notification::where('type', 'CREDIT_SALE_DUE_SOON')->count(),
            'Re-scanning should not duplicate an already-created due-soon alert'
        );
    }

    public function test_cash_register_variance_creates_notification_with_ever_created_dedup(): void
    {
        $sessionId = DB::table('cash_register_sessions')->insertGetId([
            'store_id' => $this->store->id, 'user_id' => $this->user->id,
            'opened_at' => now()->subHours(8), 'closed_at' => now(),
            'opening_cash' => 1000, 'closing_cash' => 1200, 'expected_cash' => 1250,
            'difference' => -50, 'status' => 'CLOSED',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = $this->fetchNotifications();
        $rows = collect($res->json('data'));
        $match = $rows->firstWhere('type', 'CASH_REGISTER_VARIANCE');
        $this->assertNotNull($match);
        $this->assertStringContainsString('short', $match['message']);

        // Ever-created dedup: even after marking read, re-scanning must not insert another --
        // a closed session's difference never changes, so there is nothing new to alert about.
        Notification::where('type', 'CASH_REGISTER_VARIANCE')->update(['read_at' => now()]);
        $this->fetchNotifications()->assertOk();
        $this->assertSame(
            1,
            Notification::where('type', 'CASH_REGISTER_VARIANCE')->where('reference_id', $sessionId)->count()
        );
    }

    public function test_low_stock_notification_fires_for_item_at_or_under_reorder_point(): void
    {
        $product = DB::table('products')->insertGetId([
            'name' => 'Widget', 'code' => 'WGT-1', 'sku' => 'SKU-1', 'barcode' => 'BC-1',
            'min_stock' => 5, 'selling_price' => 100, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stocks')->insert([
            'store_id' => $this->store->id, 'product_id' => $product,
            'quantity' => 3, 'available_quantity' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = $this->fetchNotifications();
        $rows = collect($res->json('data'));
        $match = $rows->firstWhere('type', 'LOW_STOCK_ITEM');
        $this->assertNotNull($match);
        $this->assertStringContainsString('Widget', $match['message']);
    }

    public function test_no_backup_ever_attempted_does_not_alert(): void
    {
        // Zero backups table rows -- a fresh install that's never run one hasn't had a backup
        // lapse, it just hasn't been exercised yet, so this must NOT read as "overdue".
        $res = $this->fetchNotifications();
        $rows = collect($res->json('data'));
        $this->assertNull($rows->firstWhere('type', 'BACKUP_STALE'));
    }

    public function test_a_store_without_an_automatic_backup_is_told_after_its_first_week(): void
    {
        $alerts = fn () => collect($this->fetchNotifications()->json('data'))->where('type', 'NO_BACKUP_SCHEDULE');
        $this->assertCount(0, $alerts(), 'A new store has a week to set it up');

        DB::table('stores')->where('id', $this->store->id)->update(['created_at' => now()->subDays(8)]);
        Cache::flush(); // The scan runs once in a while, not on every bell.
        $this->assertCount(1, $alerts());
        Cache::flush();
        $this->assertCount(1, $alerts(), 'Told once');

        $this->store->fresh()->update(['backup_settings' => ['schedule_enabled' => true]]);
        Cache::flush();
        $this->assertCount(0, $alerts(), 'Gone when the schedule is on');
    }

    public function test_backup_stale_is_a_singleton_once_a_backup_has_lapsed(): void
    {
        DB::table('backups')->insert(['company_id' => $this->store->id,
            'file_name' => 'backup-old.zip', 'backup_type' => 'full', 'status' => 'success',
            'completed_at' => now()->subDays(10), 'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
        ]);

        $res = $this->fetchNotifications();
        $rows = collect($res->json('data'));
        $matches = $rows->where('type', 'BACKUP_STALE');
        $this->assertCount(1, $matches, 'BACKUP_STALE should be a single notification, not one per check');
    }

    public function test_failed_backup_creates_one_notification_per_failed_run(): void
    {
        DB::table('backups')->insert(['company_id' => $this->store->id,
            'file_name' => 'backup-2026-09-01.zip', 'backup_type' => 'full',
            'status' => 'failed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = $this->fetchNotifications();
        $rows = collect($res->json('data'));
        $match = $rows->firstWhere('type', 'FAILED_BACKUP');
        $this->assertNotNull($match);
        $this->assertStringContainsString('backup-2026-09-01.zip', $match['message']);
    }

    public function test_unread_count_reflects_generated_alerts(): void
    {
        Customer::create(['store_id' => $this->store->id,
            'name' => 'Over Limit Co', 'code' => 'CUST-005',
            'credit_limit' => 10000, 'current_balance' => 15000,
        ]);

        $res = $this->getJson('/api/notifications/unread-count');
        $res->assertOk();
        $this->assertGreaterThanOrEqual(1, $res->json('data.count'));
    }

    public function test_supplier_payment_scan_query_count_does_not_scale_with_bill_count(): void
    {
        // generateSupplierPaymentAlerts() used Eloquent::with() (full model hydration + a
        // separate eager-loaded query per call) until this was found to take ~12s against
        // 15k+ real unpaid direct_purchases rows; rewritten to lean DB::table() + join. This
        // proves the query count stays flat as bill count grows, the same regression class as
        // DashboardControllerTest's store-count-scaling guard.
        $supplier = DB::table('suppliers')->insertGetId([
            'name' => 'Scale Test Supplier', 'code' => 'SUP-SCALE-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $insertOldUnpaid = function (int $n) use ($supplier) {
            for ($i = 0; $i < $n; $i++) {
                DB::table('direct_purchases')->insert([
                    'store_id' => $this->store->id, 'supplier_id' => $supplier,
                    'purchase_no' => 'DP-SCALE-'.uniqid('', true),
                    'purchase_date' => now()->subDays(40), 'total_amount' => 1000, 'paid_amount' => 0,
                    'payment_status' => 'UNPAID', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        };

        $insertOldUnpaid(3);
        $this->fetchNotifications()->assertOk();
        Notification::truncate();
        DB::enableQueryLog();
        $this->fetchNotifications()->assertOk();
        $threeCount = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        Notification::truncate();
        $insertOldUnpaid(20);
        DB::enableQueryLog();
        $this->fetchNotifications()->assertOk();
        $twentyThreeCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Alerts are inserted together, so neither the reads nor the inserts grow with the number of bills.
        $this->assertSame($threeCount, $twentyThreeCount, 'A per-bill query appears to have been reintroduced.');
        $this->assertSame(23, Notification::where('type', 'SUPPLIER_PAYMENT_DUE_SOON')->count());
    }

    public function test_supplier_bill_alerts_go_when_the_bill_is_paid_or_deleted_and_overdue_shows_once(): void
    {
        $supplier = DB::table('suppliers')->insertGetId(['name' => 'Sample Traders', 'code' => 'SUP-ST', 'created_at' => now(), 'updated_at' => now()]);
        $bill = fn (string $no, int $days) => DB::table('direct_purchases')->insertGetId(['store_id' => $this->store->id, 'supplier_id' => $supplier,
            'purchase_no' => $no, 'invoice_no' => $no, 'purchase_date' => now()->subDays($days), 'total_amount' => 1000, 'paid_amount' => 0,
            'payment_status' => 'UNPAID', 'created_at' => now(), 'updated_at' => now()]);
        $old = $bill('ST328', 460);
        $recent = $bill('ST400', 40);
        $alerts = function () {
            $this->fetchNotifications()->assertOk();

            return Notification::whereIn('type', ['SUPPLIER_PAYMENT_DUE_SOON', 'SUPPLIER_PAYMENT_OVERDUE'])->orderBy('id')->get()
                ->map(fn ($n) => $n->type.' '.strtok($n->message, ' '))->all();
        };

        $this->assertSame(['SUPPLIER_PAYMENT_OVERDUE ST328', 'SUPPLIER_PAYMENT_DUE_SOON ST400'], $alerts(), 'one alert a bill: overdue, or due soon');
        $this->assertSame(['SUPPLIER_PAYMENT_OVERDUE ST328', 'SUPPLIER_PAYMENT_DUE_SOON ST400'], $alerts(), 'opening again adds nothing');

        DB::table('direct_purchases')->where('id', $old)->delete();
        $this->assertSame(['SUPPLIER_PAYMENT_DUE_SOON ST400'], $alerts(), 'a deleted bill loses its alert');

        DB::table('direct_purchases')->where('id', $recent)->update(['payment_status' => 'PAID']);
        $this->assertSame([], $alerts(), 'a paid bill loses its alert');
    }

    public function test_two_people_opening_vynerix_together_share_one_set_of_alerts(): void
    {
        config(['notifications.alert_refresh_seconds' => 60]);
        Cache::partialMock()->shouldReceive('store')->with('file')->andReturn(new Repository(new ArrayStore));
        Customer::create(['store_id' => $this->store->id, 'name' => 'Over Limit', 'code' => 'SHARED-ONE', 'credit_limit' => 100, 'current_balance' => 200]);
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('data.count', 1);

        $colleague = User::create(['name' => 'Colleague', 'username' => 'shared-two', 'email' => 'shared-two@example.test', 'password' => bcrypt('secret123'), 'role' => 'admin', 'store_id' => $this->store->id]);
        Sanctum::actingAs($colleague);
        DB::enableQueryLog();
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('data.count', 1);
        $this->assertFalse(collect(DB::getQueryLog())->contains(fn ($row) => str_contains($row['query'], 'from "customers"')));
        DB::disableQueryLog();
    }

    public function test_a_dealer_invoice_still_due_after_30_days_is_announced_once(): void
    {
        $dealer = Customer::create(['store_id' => $this->store->id, 'name' => 'Erode Dealer', 'code' => 'DLR']);
        $invoice = fn (string $no, int $days, string $status) => DB::table('dealer_invoices')->insert(['store_id' => $this->store->id, 'customer_id' => $dealer->id, 'invoice_no' => $no,
            'invoice_date' => now()->subDays($days)->toDateString(), 'grand_total' => 1000, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $invoice('DI-DUE', 40, 'COMPLETED');
        $invoice('DI-NEW', 5, 'COMPLETED');
        $invoice('DI-CANCELLED', 40, 'CANCELLED');
        $this->fetchNotifications()->assertOk();
        $this->fetchNotifications()->assertOk();
        $alerts = Notification::withoutGlobalScopes()->where('type', 'UNPAID_DEALER_INVOICE')->get();
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('1,000.00 is still due', $alerts[0]->message);
        $this->assertSame('/sales/dealer-receipt', $alerts[0]->link);
    }
}
