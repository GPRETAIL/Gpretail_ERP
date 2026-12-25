<?php

namespace App\Services\Dashboards;

use App\Models\User;
use App\Services\Tenancy\StoreContext;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** What the dashboard tabs share: the store they show, how bills were paid, and what customers and suppliers are owed. */
class DashboardFigures
{
    /** Names and colours of the payment rows; a mode that is not listed is shown under its own name. */
    private const METHODS = [
        'CASH' => ['cash', 'Cash', 'emerald'], 'CARD' => ['card', 'Card', 'blue'], 'UPI' => ['upi', 'UPI', 'violet'],
        'GIFT_VOUCHER' => ['gift_voucher', 'Gift Voucher', 'amber'], 'COUPON' => ['coupon', 'Coupon', 'amber'],
        'RETURN_CREDIT' => ['return_credit', 'Return Credit Used', 'rose'], 'CREDIT' => ['credit', 'Credit / Not Paid', 'amber'],
    ];

    private const ALWAYS = ['CASH', 'CARD', 'UPI', 'CREDIT'];

    /** Stores the page may read: the one chosen at the top, or all the user works in (ResolveStoreContext). */
    public static function storeIds(): array
    {
        return array_values(array_map('intval', (array) request()->attributes->get('store_context_ids', [])));
    }

    /**
     * The store a tab shows: the one asked for on the tab, else the one chosen at the top, else null for all the user's
     * stores. The queries are limited to storeIds() whatever is asked for.
     */
    public static function storeId(array $filters): ?int
    {
        $asked = (int) (($filters['warehouse_id'] ?? null) ?: ($filters['store_id'] ?? 0));
        $ids = self::storeIds();

        return $asked ?: (count($ids) === 1 ? $ids[0] : null);
    }

    /** The stores to choose from on a tab. */
    public static function stores(?User $user): array
    {
        return $user ? app(StoreContext::class)->stores($user)->sortBy('name')->map(fn ($store) => $store->only(['id', 'name', 'code']))->values()->all() : [];
    }

    /**
     * How the bills of a period were paid, per store. The rows add up to the bills less the returns; the discount is
     * shown after them and is not in the total, because a bill's amount is already after discount.
     *
     * @param  array<int>  $storeIds
     * @return array{rows: list<array<string, mixed>>, storeTotals: array<int, float>, total: float}
     */
    public function settlement(array $storeIds, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        $bills = fn () => StoreQuery::table('pos_sales as s')->whereIn('s.store_id', $storeIds)->when($from && $to, fn ($q) => $q->whereBetween('s.sale_date', BusinessDay::range($from, $to)));
        $amounts = [];
        $add = function (string $mode, int $store, float $amount) use (&$amounts): void {
            $amounts[$mode][$store] = round(($amounts[$mode][$store] ?? 0) + $amount, 2);
        };
        $paid = $count = [];
        foreach ($bills()->join('pos_payments as p', 'p.pos_sale_id', '=', 's.id')->groupBy('s.store_id', DB::raw('UPPER(p.payment_mode)'))
            ->selectRaw('s.store_id, UPPER(p.payment_mode) as mode, SUM(p.amount) as amount, COUNT(DISTINCT s.id) as bills')->get() as $row) {
            $count[$row->mode] = ($count[$row->mode] ?? 0) + (int) $row->bills;
            $add($row->mode, (int) $row->store_id, (float) $row->amount);
            $paid[(int) $row->store_id] = ($paid[(int) $row->store_id] ?? 0) + (float) $row->amount;
        }

        // A bill keeps its payments in pos_payments; one that has none and is not open was paid by the mode saved on it.
        $hasPayments = 'EXISTS (SELECT 1 FROM pos_payments pp WHERE pp.pos_sale_id = s.id)';
        $open = "(s.is_credit = 1 OR UPPER(COALESCE(s.payment_mode, '')) IN ('CREDIT', 'UNSETTLED') OR s.status IN ('CREDIT', 'UNSETTLED'))";
        $kind = "CASE WHEN {$hasPayments} THEN 'PAYMENTS' WHEN {$open} THEN 'CREDIT' ELSE UPPER(COALESCE(NULLIF(s.payment_mode, ''), 'CASH')) END";
        $credit = 'CASE WHEN r.id IS NULL THEN 0 WHEN r.total_refund > s.grand_total THEN s.grand_total ELSE r.total_refund END';
        $each = $bills()->leftJoin('pos_returns as r', 'r.id', '=', 's.applied_pos_return_id')
            ->selectRaw("s.store_id, {$kind} as kind, s.grand_total, COALESCE(s.change_amount, 0) as change_amount, {$credit} as return_credit, COALESCE(s.discount_amount, 0) as discount, CASE WHEN {$open} THEN 1 ELSE 0 END as is_open, r.id as return_id");
        // Grouped outside, because MariaDB does not group by an expression that looks into another table.
        foreach (DB::query()->fromSub($each, 'b')->groupBy('store_id', 'kind')
            ->selectRaw('store_id, kind, SUM(grand_total) as total, SUM(change_amount) as change_given, SUM(return_credit) as return_credit, SUM(discount) as discount, COUNT(*) as bills, SUM(is_open) as open_bills, COUNT(return_id) as credit_bills')->get() as $row) {
            $store = (int) $row->store_id;
            $mode = $row->kind === 'PAYMENTS' ? 'CREDIT' : $row->kind;
            $count[$mode] = ($count[$mode] ?? 0) + (int) ($row->kind === 'PAYMENTS' ? $row->open_bills : $row->bills);
            $count['RETURN_CREDIT'] = ($count['RETURN_CREDIT'] ?? 0) + (int) $row->credit_bills;
            $rest = (float) $row->total - (float) $row->return_credit;
            if ($row->kind === 'PAYMENTS') {
                $add('CASH', $store, -(float) $row->change_given);
                $rest -= ($paid[$store] ?? 0) - (float) $row->change_given;
            }
            $add('RETURN_CREDIT', $store, (float) $row->return_credit);
            $add($mode, $store, $rest);
            $add('DISCOUNT', $store, -(float) $row->discount);
        }
        foreach (StoreQuery::table('pos_returns')->whereIn('store_id', $storeIds)->when($from && $to, fn ($q) => $q->whereBetween('return_date', BusinessDay::range($from, $to)))
            ->groupBy('store_id')->selectRaw('store_id, SUM(total_refund) as amount')->get() as $row) {
            $add('RETURN', (int) $row->store_id, -abs((float) $row->amount));
        }

        $rows = [];
        $storeTotals = array_fill_keys($storeIds, 0.0);
        $modes = array_unique([...array_keys(self::METHODS), ...array_diff(array_keys($amounts), ['RETURN', 'DISCOUNT'])]);
        foreach ([...$modes, 'RETURN', 'DISCOUNT'] as $mode) {
            $values = array_map(fn ($store) => $amounts[$mode][$store] ?? 0.0, array_combine($storeIds, $storeIds));
            if (! array_filter($values) && ! in_array($mode, [...self::ALWAYS, 'RETURN', 'DISCOUNT'], true)) {
                continue;
            }
            [$key, $label, $color] = match ($mode) {
                'RETURN' => ['return', 'Return', 'rose'],
                'DISCOUNT' => ['discount', 'Discount Given (not in total)', 'slate'],
                default => self::METHODS[$mode] ?? [strtolower($mode), ucwords(strtolower(str_replace('_', ' ', $mode))), 'slate'],
            };
            $rows[] = ['key' => $key, 'label' => $label, 'color' => $color, 'bills' => $count[$mode] ?? 0, 'values' => $values, 'total' => round(array_sum($values), 2)];
            if ($mode !== 'DISCOUNT') {
                foreach ($values as $store => $value) {
                    $storeTotals[$store] = round($storeTotals[$store] + $value, 2);
                }
            }
        }

        return ['rows' => $rows, 'storeTotals' => $storeTotals, 'total' => round(array_sum($storeTotals), 2)];
    }

    /** What customers owe or suppliers are owed now, from the accounts: the figure of Finance > Receivable and Payable. */
    public function owed(string $side, ?int $storeId = null): float
    {
        $accounts = fn ($q) => $side === 'payable' ? $q->where('a.group_code', 'sundry_creditors')
            : $q->where(fn ($w) => $w->where('a.group_code', 'sundry_debtors')->orWhere('a.system_key', 'pos_receivable'));
        $stores = $storeId ? array_values(array_intersect(self::storeIds(), [$storeId])) : self::storeIds();
        $opening = $accounts(DB::table('ledger_accounts as a')->whereIn('a.store_id', $stores))->sum('a.opening_balance');
        $moved = $accounts(DB::table('voucher_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')->whereIn('l.store_id', $stores))
            ->where('l.voucher_date', '<=', BusinessDay::today())->selectRaw('SUM(l.debit) - SUM(l.credit) as net')->value('net');

        return round(((float) $opening + (float) $moved) * ($side === 'payable' ? -1 : 1), 2);
    }
}
