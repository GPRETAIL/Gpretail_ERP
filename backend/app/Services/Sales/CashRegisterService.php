<?php

namespace App\Services\Sales;

use App\Models\CashRegisterSession;
use App\Models\Employee;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\SystemConfiguration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One counter's cash drawer from Cash Opening to Cash Closing.
 *
 * A session opens with the counted float. While it is open, the drawer takes the cash part of every bill
 * billed on that counter (POS Sales and POS Old both write pos_sales) less the change handed back, and the cash
 * collected there in Settlement for any bill, and pays out cash refunds. At closing the counted notes are compared with what should be there:
 *   expected = opening + cash sales - cash refunds - counter expenses;  difference = counted - expected.
 * A session without a counter covers bills and returns that have no counter.
 */
class CashRegisterService
{
    /** Notes and coins counted at opening and closing, largest first. */
    public const DENOMINATIONS = [2000, 500, 200, 100, 50, 20, 10, 5, 2, 1];

    /** @return array{0: array<string, int>, 1: float} the counts keyed by note and their total */
    public static function countDenominations(array $input): array
    {
        $counts = [];
        $total = 0;
        foreach (self::DENOMINATIONS as $note) {
            $count = max(0, (int) ($input['count_'.$note] ?? 0));
            $counts[(string) $note] = $count;
            $total += $count * $note;
        }

        return [$counts, (float) $total];
    }

    /** What POS does when a bill is made on a counter whose cash is not opened (Sales Customisation). */
    public const CASH_OPENING_MODES = ['off', 'warn', 'block'];

    /**
     * Sales Customisation > "Cash Opening before billing": off (nothing), warn (POS shows a notice, billing still
     * works) or block (no bill until the counter's cash is opened). Warn unless the store chose otherwise; a store
     * that only ever switched the old yes/no setting off stays off.
     */
    public function cashOpeningMode(int $storeId): string
    {
        $value = json_decode((string) (DB::table('stores')->where('id', $storeId)->value('receipt_customization') ?? ''), true) ?: [];
        $mode = $value['cashOpeningCheck'] ?? null;
        if (in_array($mode, self::CASH_OPENING_MODES, true)) {
            return $mode;
        }

        return ($value['requireCashOpening'] ?? true) === false ? 'off' : 'warn';
    }

    /** True when a bill is refused until the counter's cash is opened (mode block). */
    public function cashOpeningRequired(int $storeId): bool
    {
        return $this->cashOpeningMode($storeId) === 'block';
    }

    /**
     * Whether a bill may be saved on this counter now: a counter is needed, and (when the store blocks on it) its
     * cash must be opened first. Returns null when it may, else ['code' => COUNTER_REQUIRED|CASH_NOT_OPENED, 'message'].
     */
    public function billingBlock(int $storeId, ?int $counterId, ?string $counterName = null): ?array
    {
        if (! config('pos.billing_checks', true)) {
            return null;
        }
        if (! $counterId) {
            return ['code' => 'COUNTER_REQUIRED', 'message' => 'Select your counter before billing.'];
        }
        if ($this->cashOpeningRequired($storeId) && ! $this->openSession($storeId, $counterId)) {
            $name = $counterName ?: 'this counter';

            return ['code' => 'CASH_NOT_OPENED', 'message' => "Open the cash for {$name} (Sales > Cash Opening) before billing."];
        }

        return null;
    }

    /**
     * Mode "warn": a notice for POS when the counter's cash is not opened, with the same shape as a block. Billing is
     * not refused. Null when the cash is open, there is no counter yet, or the store does not warn.
     */
    public function cashWarning(int $storeId, ?int $counterId, ?string $counterName = null): ?array
    {
        if (! config('pos.billing_checks', true) || ! $counterId || $this->cashOpeningMode($storeId) !== 'warn' || $this->openSession($storeId, $counterId)) {
            return null;
        }
        $name = $counterName ?: 'this counter';

        return ['code' => 'CASH_NOT_OPENED', 'message' => "Cash is not opened for {$name}. Open it in Sales > Cash Opening so the day's cash adds up."];
    }

    public function openSession(int $storeId, ?int $counterId): ?CashRegisterSession
    {
        return CashRegisterSession::where('store_id', $storeId)
            ->where('status', 'OPEN')
            ->when($counterId, fn ($q) => $q->where('counter_id', $counterId), fn ($q) => $q->whereNull('counter_id'))
            ->orderByDesc('id')
            ->first();
    }

    /** @return list<int> counters of this store whose drawer is open */
    public function openCounterIds(int $storeId): array
    {
        return CashRegisterSession::where('store_id', $storeId)->where('status', 'OPEN')->whereNotNull('counter_id')
            ->pluck('counter_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function open(int $storeId, int $userId, array $data): CashRegisterSession
    {
        $counterId = isset($data['counterId']) ? (int) $data['counterId'] : null;
        [$counts, $counted] = self::countDenominations($data);
        // Another client may send the amount itself instead of the note counts.
        $openingCash = array_key_exists('opening_cash', $data) && ! array_sum($counts) ? (float) $data['opening_cash'] : $counted;

        return DB::transaction(function () use ($storeId, $userId, $data, $counterId, $counts, $openingCash) {
            $this->lockCounter($storeId, $counterId);
            if ($this->openSession($storeId, $counterId)) {
                throw ValidationException::withMessages(['counterId' => $this->counterLabel($counterId).' is already open. Close it in Cash Closing before opening it again.']);
            }

            return CashRegisterSession::create([
                'store_id' => $storeId,
                'user_id' => $userId,
                // Only with "Billing date after cash closing" on: the session then also counts late bills for its date.
                'business_date' => ($state = app(BusinessDate::class)->forCounter($storeId, $counterId))['mode'] === 'off' ? null : $state['date'],
                'counter_id' => $counterId,
                'location_id' => ($data['locationId'] ?? null) ?: null,
                'paid_by_employee_id' => ($data['paidByEmployeeId'] ?? null) ?: null,
                'cashier_employee_id' => ($data['cashierEmployeeId'] ?? null) ?: null,
                'opened_at' => now(),
                'opening_cash' => $openingCash,
                'opening_denominations' => $counts,
                'status' => 'OPEN',
                'notes' => $data['notes'] ?? null,
            ]);
        });
    }

    /**
     * The cash that should be in an open drawer before counter expenses.
     *
     * @return array{opening: float, cash_sales: float, cash_refunds: float, expected_before_expenses: float}
     */
    public function position(CashRegisterSession $session, ?Carbon $until = null): array
    {
        $until ??= now();
        $from = $this->countsFrom($session);
        $sales = PosSale::where('store_id', $session->store_id)
            ->where('sale_date', '>=', $from)->where('sale_date', '<=', $until)
            ->when($session->counter_id, fn ($q) => $q->where('counter_id', $session->counter_id), fn ($q) => $q->whereNull('counter_id'));
        $saleIds = (clone $sales)->select('id');
        $cashTaken = $this->billCash($saleIds) + $this->collectedCash($session, $until);
        $changeGiven = (float) (clone $sales)->sum('change_amount');

        // A return paid out in cash leaves the drawer. One applied as credit to a new bill only leaves it by
        // the part the bill didn't use up.
        $returns = PosReturn::where('store_id', $session->store_id)->where('refund_mode', 'CASH')
            ->where('return_date', '>=', $from)->where('return_date', '<=', $until)
            ->when($session->counter_id, fn ($q) => $q->where('counter_id', $session->counter_id), fn ($q) => $q->whereNull('counter_id'))
            ->get();
        $appliedTo = PosSale::whereIn('id', $returns->pluck('credit_applied_to_sale_id')->filter())->pluck('grand_total', 'id');
        // What was taken off the customer's due on the bill (due_adjusted) was never paid out.
        $cashRefunds = $returns->sum(fn ($return) => max(0, (float) $return->total_refund - (float) ($return->due_adjusted ?? 0)
            - ($return->credit_applied_to_sale_id ? (float) ($appliedTo[$return->credit_applied_to_sale_id] ?? 0) : 0)));

        // Gift vouchers sold for cash come into this counter's drawer; one cancelled for cash goes back out of it.
        $vouchers = DB::table('gift_credits')->where('store_id', $session->store_id)->where('kind', 'GIFT_VOUCHER')->where('payment_mode', 'CASH')
            ->when($session->counter_id, fn ($q) => $q->where('counter_id', $session->counter_id), fn ($q) => $q->whereNull('counter_id'));
        $voucherCash = (float) (clone $vouchers)->where('created_at', '>=', $from)->where('created_at', '<=', $until)->sum('original_amount');
        $voucherRefunds = (float) (clone $vouchers)->where('cancelled_at', '>=', $from)->where('cancelled_at', '<=', $until)->sum('original_amount');

        $opening = (float) $session->opening_cash;
        $cashSales = round($cashTaken - $changeGiven + $voucherCash, 2);
        $cashRefunds = round($cashRefunds + $voucherRefunds, 2);

        return [
            'opening' => $opening,
            'cash_sales' => $cashSales,
            'cash_refunds' => $cashRefunds,
            'expected_before_expenses' => round($opening + $cashSales - $cashRefunds, 2),
        ];
    }

    /** Cash paid on these bills when they were made. What Settlement collected on them later is left to collectedCash(). */
    private function billCash(Builder $saleIds): float
    {
        return (float) DB::table('pos_payments as p')->whereIn('p.pos_sale_id', $saleIds)->where('p.payment_mode', 'CASH')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('settlements as c')->join('pos_sales as s', 's.settlement_id', '=', 'c.id')
                ->whereColumn('s.id', 'p.pos_sale_id')->whereColumn('c.batch_no', 'p.reference_no'))
            ->sum('p.amount');
    }

    /**
     * Cash collected in Settlement while this drawer was open, whatever day the bill is from. It went into the drawer
     * of the counter saved on the settlement; without one, the counter of who collected it, else the bill's counter.
     */
    private function collectedCash(CashRegisterSession $session, Carbon $until): float
    {
        $counter = 'COALESCE(c.counter_id, k.id, s.counter_id)';

        return (float) DB::table('settlements as c')->join('pos_sales as s', 's.settlement_id', '=', 'c.id')
            ->join('pos_payments as p', fn ($join) => $join->on('p.pos_sale_id', '=', 's.id')->on('p.reference_no', '=', 'c.batch_no'))
            ->leftJoin('users as u', 'u.id', '=', 'c.settled_by')
            ->leftJoin('system_configurations as k', fn ($join) => $join->on('k.id', '=', 'u.counter_id')->on('k.store_id', '=', 'c.store_id'))
            ->where('c.store_id', $session->store_id)->where('p.payment_mode', 'CASH')
            ->where('c.created_at', '>=', $session->opened_at)->where('c.created_at', '<=', $until)
            ->when($session->counter_id, fn ($q) => $q->whereRaw("$counter = ?", [$session->counter_id]), fn ($q) => $q->whereRaw("$counter IS NULL"))
            ->sum('p.amount');
    }

    /**
     * Where a session's count starts: its opening, or earlier for bills made after the counter's previous closing
     * that were dated this session's business date (Billing date after cash closing). Never before that closing.
     */
    public function countsFrom(CashRegisterSession $session): Carbon
    {
        $opened = Carbon::parse($session->opened_at);
        if (! $session->business_date) {
            return $opened;
        }
        $dayStart = Carbon::parse($session->business_date->format('Y-m-d'), config('app.business_timezone'))->startOfDay()->setTimezone(config('app.timezone'));
        if ($dayStart->gte($opened)) {
            return $opened;
        }
        $previousClose = CashRegisterSession::where('store_id', $session->store_id)->where('status', 'CLOSED')->where('id', '!=', $session->id)
            ->when($session->counter_id, fn ($q) => $q->where('counter_id', $session->counter_id), fn ($q) => $q->whereNull('counter_id'))
            ->where('closed_at', '<=', $opened)->max('closed_at');

        return $previousClose ? $dayStart->max(Carbon::parse($previousClose)) : $dayStart;
    }

    /** Cash Opening: cash already taken on bills dated this counter's next business date, made after its closing. */
    public function lateBillsCash(int $storeId, ?int $counterId): array
    {
        $state = app(BusinessDate::class)->forCounter($storeId, $counterId);
        $dayStart = Carbon::parse($state['date'], config('app.business_timezone'))->startOfDay()->setTimezone(config('app.timezone'));
        $lastClose = CashRegisterSession::where('store_id', $storeId)->where('status', 'CLOSED')
            ->when($counterId, fn ($q) => $q->where('counter_id', $counterId), fn ($q) => $q->whereNull('counter_id'))->max('closed_at');
        $from = $lastClose ? $dayStart->max(Carbon::parse($lastClose)) : $dayStart;
        $sales = PosSale::where('store_id', $storeId)->where('sale_date', '>=', $from)->where('sale_date', '<', $dayStart->copy()->addDay())
            ->whereColumn('billed_at', '<', 'sale_date')
            ->when($counterId, fn ($q) => $q->where('counter_id', $counterId), fn ($q) => $q->whereNull('counter_id'));
        $cash = $this->billCash((clone $sales)->select('id')) - (float) (clone $sales)->sum('change_amount');

        return ['business_date' => $state['date'], 'bills' => (clone $sales)->count(), 'cash' => round($cash, 2)];
    }

    public function close(int $storeId, array $data): CashRegisterSession
    {
        $counterId = isset($data['counterId']) ? (int) $data['counterId'] : null;
        [$counts, $counted] = self::countDenominations($data);
        $closingCash = array_key_exists('closing_cash', $data) && ! array_sum($counts) ? (float) $data['closing_cash'] : $counted;
        $expenses = round(max(0, (float) ($data['counterExpenses'] ?? 0)), 2);

        return DB::transaction(function () use ($storeId, $data, $counterId, $counts, $closingCash, $expenses) {
            $this->lockCounter($storeId, $counterId);
            $session = $this->openSession($storeId, $counterId);
            if (! $session) {
                throw ValidationException::withMessages(['counterId' => $this->counterLabel($counterId).' is not open. Open it in Cash Opening first.']);
            }
            $closedAt = now();
            $position = $this->position($session, $closedAt);
            $expected = round($position['expected_before_expenses'] - $expenses, 2);
            $session->update([
                'closed_at' => $closedAt,
                'closing_cash' => $closingCash,
                'closing_denominations' => $counts,
                'counter_expenses' => $expenses,
                'cash_sales' => $position['cash_sales'],
                'cash_refunds' => $position['cash_refunds'],
                'expected_cash' => $expected,
                'difference' => round($closingCash - $expected, 2),
                'received_by_employee_id' => ($data['receivedByEmployeeId'] ?? null) ?: null,
                'cashier_employee_id' => ($data['cashierEmployeeId'] ?? null) ?: $session->cashier_employee_id,
                'notes' => trim((string) ($data['notes'] ?? '')) ?: $session->notes,
                'status' => 'CLOSED',
                'closing_no' => $this->nextClosingNo($storeId),
            ]);

            return $session->refresh();
        });
    }

    public function nextClosingNo(int $storeId): int
    {
        return (int) CashRegisterSession::where('store_id', $storeId)->max('closing_no') + 1;
    }

    /** Dropdown options: the store's active counters, locations and employees. */
    public function configOptions(string $type): Collection
    {
        return SystemConfiguration::where('is_active', true)
            ->where(fn ($q) => $q->where('key', $type)->orWhere('config_key', $type)->orWhere('group', $type)->orWhere('group_name', $type))
            ->orderBy('id')->get()
            ->map(fn ($row) => ['id' => $row->id, 'name' => $row->value ?? $row->config_value]);
    }

    public function employeeOptions(): Collection
    {
        return Employee::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code'])
            ->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'employee_code' => $row->code]);
    }

    /** Serialises opening and closing of the same counter so two tills can't open or close it at once. */
    private function lockCounter(int $storeId, ?int $counterId): void
    {
        CashRegisterSession::where('store_id', $storeId)
            ->when($counterId, fn ($q) => $q->where('counter_id', $counterId), fn ($q) => $q->whereNull('counter_id'))
            ->lockForUpdate()->get(['id']);
    }

    private function counterLabel(?int $counterId): string
    {
        $name = $counterId ? SystemConfiguration::whereKey($counterId)->value('value') : null;

        return $name ? "Counter {$name}" : 'This counter';
    }
}
