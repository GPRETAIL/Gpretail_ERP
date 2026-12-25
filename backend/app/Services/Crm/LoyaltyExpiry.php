<?php

namespace App\Services\Crm;

use App\Models\Customer;
use App\Models\Store;
use App\Services\Messaging\MessageGateway;
use App\Services\Notifications\StoreAlerts;
use App\Services\Platform\SyncApprovals;
use App\Services\Sales\BusinessDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Nightly, per store: points past their expiry date leave customers' balances (EXPIRE rows), and customers whose
 * points expire within 7 days get one reminder on the first channel that reaches them (Settings > Messaging).
 */
class LoyaltyExpiry
{
    public const REMIND_DAYS = 7;

    public function __construct(private LoyaltyLedger $ledger, private MessageGateway $gateway) {}

    /** @return array{customers: int, points: int, reminded: int, not_reminded: int} */
    public function run(int $storeId): array
    {
        $today = BusinessDate::today()->toDateString();
        $customers = DB::table('loyalty_transactions')->where('store_id', $storeId)->whereIn('type', LoyaltyLedger::IN)
            ->where('remaining', '>', 0)->whereNotNull('expires_at')->whereDate('expires_at', '<', $today)->distinct()->pluck('customer_id');
        $points = 0;
        foreach ($customers as $customerId) {
            $points += DB::transaction(function () use ($customerId, $today) {
                $customer = Customer::query()->withoutGlobalScopes()->whereKey($customerId)->lockForUpdate()->first();

                return $customer ? $this->ledger->expire($customer, $today) : 0;
            });
        }

        return ['customers' => $customers->count(), 'points' => $points, ...$this->remind($storeId)];
    }

    /** Customers with points expiring in the next $days days, soonest first (at most 500). */
    public function upcoming(int $storeId, int $days): Collection
    {
        return DB::table('loyalty_transactions as t')->join('customers as c', 'c.id', '=', 't.customer_id')
            ->where('t.store_id', $storeId)->whereIn('t.type', LoyaltyLedger::IN)->where('t.remaining', '>', 0)
            ->whereBetween('t.expires_at', [BusinessDate::today()->toDateString(), BusinessDate::today()->addDays($days)->toDateString()])
            ->selectRaw('t.customer_id, c.name, c.phone, MIN(t.expires_at) as expires_at, SUM(t.remaining) as points')
            ->groupBy('t.customer_id', 'c.name', 'c.phone')->orderBy('expires_at')->limit(500)->get()
            ->map(fn ($r) => ['customer_id' => (int) $r->customer_id, 'name' => $r->name, 'phone' => $r->phone,
                'expires_at' => substr((string) $r->expires_at, 0, 10), 'points' => (int) $r->points]);
    }

    /**
     * Reminds each customer once per expiry date, as soon as it is REMIND_DAYS away or less: a night this did not run, or a
     * message that was refused, is made up on the next one. The admins hear who could not be told, and why.
     *
     * @return array{reminded: int, not_reminded: int}
     */
    private function remind(int $storeId): array
    {
        $today = BusinessDate::today();
        $due = DB::table('loyalty_transactions as t')->where('t.store_id', $storeId)->whereIn('t.type', LoyaltyLedger::IN)->where('t.remaining', '>', 0)
            ->whereDate('t.expires_at', '>=', $today->toDateString())->whereDate('t.expires_at', '<=', $today->copy()->addDays(self::REMIND_DAYS)->toDateString())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('loyalty_transactions as r')->whereColumn('r.customer_id', 't.customer_id')
                ->whereColumn('r.expires_at', 't.expires_at')->whereNotNull('r.reminded_at'))
            ->groupBy('t.customer_id', 't.expires_at')->orderBy('t.expires_at')->selectRaw('t.customer_id, t.expires_at, SUM(t.remaining) as points')->get();
        $lots = fn (object $row) => DB::table('loyalty_transactions')->where('customer_id', $row->customer_id)->where('expires_at', $row->expires_at);
        if (SyncApprovals::replaying()) {
            // A copy of the run on the shop's own server, which sends the reminders. Noted here, so none goes out again if this server takes over.
            $due->each(fn (object $row) => $lots($row)->update(['reminded_at' => now()]));

            return ['reminded' => 0, 'not_reminded' => 0];
        }
        $channels = $due->isEmpty() ? [] : $this->gateway->available($storeId);
        if (! $channels) {
            return ['reminded' => 0, 'not_reminded' => 0];
        }
        $store = (string) Store::query()->withoutGlobalScopes()->whereKey($storeId)->value('name');
        $customers = Customer::query()->withoutGlobalScopes()->whereIn('id', $due->pluck('customer_id')->unique())->where('disable_loyalty', false)
            ->get(['id', 'name', 'phone', 'email'])->keyBy('id');
        $sent = 0;
        $missed = [];
        foreach ($due as $row) {
            $customer = $customers->get($row->customer_id);
            // Noted before it is sent: two runs at the same time never send the same reminder.
            if (! $customer || ! $lots($row)->whereNull('reminded_at')->update(['reminded_at' => now()])) {
                continue;
            }
            $reached = false;
            $reason = null;
            foreach ($channels as $channel) {
                $to = $channel === 'email' ? (string) $customer->email : (string) $customer->phone;
                if ($to === '') {
                    continue;
                }
                $result = $this->gateway->sendReminder($storeId, $channel, $to, ['name' => $customer->name, 'points' => (int) $row->points,
                    'date' => Carbon::parse($row->expires_at)->format('d M Y'), 'store' => $store]);
                if ($result['ok']) {
                    $reached = true;
                    break;
                }
                $reason ??= empty($result['skipped']) ? $result['message'] : null;
            }
            if ($reached) {
                $sent++;

                continue;
            }
            $lots($row)->update(['reminded_at' => null]);
            if ($reason !== null) {
                $missed[$customer->id] = $reason;
            }
        }
        if ($missed) {
            StoreAlerts::toAdmins($storeId, ['type' => 'LOYALTY_REMINDER_FAILED', 'title' => 'Points reminders not sent',
                'message' => count($missed).' customer(s) could not be told that their points expire soon. '.rtrim((string) reset($missed), '. ')
                    .'. Check Settings > Messaging. It is tried again every day until the points expire.', 'link' => '/settings/messaging']);
        }

        return ['reminded' => $sent, 'not_reminded' => count($missed)];
    }
}
