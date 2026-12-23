<?php

namespace App\Services\Crm;

use App\Models\Customer;
use App\Models\Store;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer groups from POS bills, for the CRM Analyser page and the CRM dashboard, so both show the same numbers.
 * Cancelled bills never count, and refunds are taken off what a customer spent. Every customer with a bill is in
 * exactly one group: the first of GROUPS whose rule fits (see group()).
 */
class CustomerAnalyser
{
    public const GROUPS = [
        'new' => 'New', 'champions' => 'Champions', 'loyal' => 'Loyal', 'active' => 'Active',
        'attention' => 'Needs attention', 'at_risk' => 'At risk', 'lost' => 'Lost', 'one_bill' => 'One bill only',
    ];

    /** Days are counted in business days (India time); bills and spend are over the customer's whole history. */
    public const DEFAULTS = [
        'new_days' => 30, 'attention_days' => 60, 'risk_days' => 90, 'lost_days' => 180,
        'loyal_bills' => 5, 'champion_bills' => 10, 'champion_spend' => 0,
    ];

    /** Bills that are not sales. */
    public const NOT_SALES = ['CANCELLED', 'CANCELED', 'RETURNED'];

    /** @return array<string, int> */
    public function rules(?int $storeId): array
    {
        $saved = $storeId ? Store::withoutGlobalScopes()->find($storeId)?->customer_group_rules : null;

        return array_map('intval', [...self::DEFAULTS, ...array_intersect_key((array) $saved, self::DEFAULTS)]);
    }

    /**
     * Customers with at least one bill: bills, spent, first_visit, last_visit, visit_days and customer_group.
     *
     * @return Builder<Customer>
     */
    public function customers(array $rules, ?int $storeId = null): Builder
    {
        [$group, $bindings] = $this->group($rules);

        return Customer::query()
            ->joinSub($this->bills($storeId), 'b', 'b.customer_id', '=', 'customers.id')
            ->leftJoinSub($this->refunds($storeId), 'f', 'f.customer_id', '=', 'customers.id')
            ->select(['customers.id', 'customers.code', 'customers.name', 'customers.phone', 'customers.loyalty_points', 'customers.current_balance',
                'b.bills', 'b.first_visit', 'b.last_visit', 'b.visit_days'])
            ->selectRaw('b.billed - COALESCE(f.refunded, 0) as spent')
            ->selectRaw("$group as customer_group", $bindings);
    }

    /** @param Builder<Customer> $customers */
    public function inGroup(Builder $customers, string $key, array $rules): Builder
    {
        [$group, $bindings] = $this->group($rules);

        return $customers->whereRaw("$group = ?", [...$bindings, $key]);
    }

    /** Customers whose last bill was $days days ago or earlier. */
    public function notSeenFor(Builder $customers, int $days): Builder
    {
        return $customers->where('b.last_visit', '<', $this->since($days));
    }

    /** @return array<string, array{label: string, count: int, pct: float, spent: float}> every group, also the empty ones */
    public function groups(array $rules, ?int $storeId = null): array
    {
        $found = DB::query()->fromSub($this->customers($rules, $storeId)->toBase(), 'c')
            ->selectRaw('customer_group, COUNT(*) as customers, SUM(spent) as spent')->groupBy('customer_group')->get()->keyBy('customer_group');
        $total = max(1, (int) $found->sum('customers'));
        $groups = [];
        foreach (self::GROUPS as $key => $label) {
            $count = (int) ($found[$key]->customers ?? 0);
            $groups[$key] = ['label' => $label, 'count' => $count, 'pct' => round($count * 100 / $total, 1), 'spent' => round((float) ($found[$key]->spent ?? 0), 2)];
        }

        return $groups;
    }

    /** Days between visits, once there are two; several bills on one day are one visit. */
    public function usualGap(object $visits): ?int
    {
        return $visits->visit_days > 1 ? (int) round($this->day($visits->first_visit)->diffInDays($this->day($visits->last_visit)) / ($visits->visit_days - 1)) : null;
    }

    /** What was refunded to one customer. */
    public function refunded(int $customerId): float
    {
        return (float) DB::query()->fromSub($this->refunds(null), 'f')->where('customer_id', $customerId)->value('refunded');
    }

    /** One customer as the list shows it. */
    public function row(object $customer): array
    {
        $first = $this->day($customer->first_visit);
        $last = $this->day($customer->last_visit);
        $bills = (int) $customer->bills;

        return [
            'id' => (int) $customer->id, 'code' => $customer->code, 'name' => $customer->name, 'phone' => $customer->phone,
            'group' => self::GROUPS[$customer->customer_group], 'last_visit' => $last->toDateString(),
            'days_since' => max(0, (int) $last->diffInDays(Carbon::parse(BusinessDay::today()), false)),
            'first_visit' => $first->toDateString(), 'bills' => $bills, 'spent' => round((float) $customer->spent, 2),
            'average_bill' => round((float) $customer->spent / $bills, 2),
            'usual_gap' => $this->usualGap($customer),
            'points' => (int) $customer->loyalty_points,
        ];
    }

    /**
     * Of the customers who first bought in a month, how many came back in each month after it.
     *
     * @return list<array{month: string, customers: int, returned: list<int>}> oldest month first
     */
    public function returning(int $months = 12, ?int $storeId = null): array
    {
        $now = Carbon::parse(BusinessDay::today())->startOfMonth();
        $from = $now->copy()->subMonths($months - 1)->format('Y-m');
        $month = 'SUBSTR('.BusinessDay::dateSql('sale_date').', 1, 7)';
        $visits = fn () => $this->sales($storeId)->selectRaw("customer_id, $month as visit_month")->groupBy('customer_id')->groupByRaw($month);
        $rows = DB::query()->fromSub($visits(), 'v')
            ->joinSub(DB::query()->fromSub($visits(), 'x')->selectRaw('customer_id, MIN(visit_month) as first_month')->groupBy('customer_id'), 's', 's.customer_id', '=', 'v.customer_id')
            ->where('s.first_month', '>=', $from)->selectRaw('s.first_month, v.visit_month, COUNT(*) as customers')
            ->groupBy('s.first_month', 'v.visit_month')->get()->groupBy('first_month');
        $result = [];
        for ($start = $now->copy()->subMonths($months - 1); $start->lte($now); $start->addMonth()) {
            $counts = ($rows[$start->format('Y-m')] ?? collect())->pluck('customers', 'visit_month');
            $returned = [];
            for ($later = $start->copy()->addMonth(); $later->lte($now); $later->addMonth()) {
                $returned[] = (int) ($counts[$later->format('Y-m')] ?? 0);
            }
            $result[] = ['month' => $start->format('Y-m'), 'customers' => (int) ($counts[$start->format('Y-m')] ?? 0), 'returned' => $returned];
        }

        return $result;
    }

    /** Birthdays and wedding anniversaries from today for $days days, soonest first. 29 February is kept on 28 February in other years. */
    public function celebrations(int $days): Collection
    {
        $today = Carbon::parse(BusinessDay::today());
        $dates = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $today->copy()->addDays($i);
            $dates[$date->format('m-d')] ??= $date->toDateString();
            if ($date->format('m-d') === '02-28' && ! $date->isLeapYear()) {
                $dates['02-29'] ??= $date->toDateString();
            }
        }
        $months = array_values(array_unique(array_map(fn ($day) => substr($day, 0, 2), array_keys($dates))));
        $found = collect();
        foreach (['date_of_birth' => 'Birthday', 'marriage_date' => 'Anniversary'] as $column => $event) {
            StoreQuery::table('customers')->where('is_active', true)->whereNotNull($column)
                ->where(function ($query) use ($months, $column): void {
                    foreach ($months as $month) {
                        $query->orWhereMonth($column, $month);
                    }
                })->get(['id', 'name', 'phone', 'loyalty_points', $column])
                ->each(function ($customer) use ($dates, $column, $event, $found): void {
                    if ($date = $dates[substr((string) $customer->$column, 5, 5)] ?? null) {
                        $found->push(['customer_id' => (int) $customer->id, 'name' => $customer->name, 'phone' => $customer->phone, 'event' => $event, 'date' => $date, 'points' => (int) $customer->loyalty_points]);
                    }
                });
        }

        return $found->sortBy([['date', 'asc'], ['name', 'asc']])->values();
    }

    /** Bills that count, of known customers. */
    private function sales(?int $storeId): QueryBuilder
    {
        return StoreQuery::table('pos_sales')->whereNotNull('customer_id')->whereNotIn('status', self::NOT_SALES)
            ->when($storeId, fn ($query) => $query->where('store_id', $storeId));
    }

    private function bills(?int $storeId): QueryBuilder
    {
        return $this->sales($storeId)->groupBy('customer_id')->selectRaw('customer_id, COUNT(*) as bills, SUM(grand_total) as billed, MIN(sale_date) as first_visit, '
            .'MAX(sale_date) as last_visit, COUNT(DISTINCT '.BusinessDay::dateSql('sale_date').') as visit_days');
    }

    /** Refunds, by the customer on the return or else on its bill. A bill that does not count takes its refund with it. */
    private function refunds(?int $storeId): QueryBuilder
    {
        return StoreQuery::table('pos_returns as r')->leftJoin('pos_sales as s', 's.id', '=', 'r.pos_sale_id')
            ->whereNotIn('r.status', ['CANCELLED', 'CANCELED'])
            ->where(fn ($query) => $query->whereNull('s.id')->orWhereNotIn('s.status', self::NOT_SALES))
            ->when($storeId, fn ($query) => $query->where('r.store_id', $storeId))
            ->selectRaw('COALESCE(r.customer_id, s.customer_id) as customer_id, SUM(r.total_refund) as refunded')
            ->groupByRaw('COALESCE(r.customer_id, s.customer_id)');
    }

    /** @return array{0: string, 1: list<mixed>} the group of a row of customers(), and its bindings */
    private function group(array $rules): array
    {
        return ['CASE WHEN b.first_visit >= ? THEN \'new\' WHEN b.bills = 1 THEN \'one_bill\' WHEN b.last_visit < ? THEN \'lost\' '
            .'WHEN b.last_visit < ? THEN \'at_risk\' WHEN b.last_visit < ? THEN \'attention\' '
            .'WHEN b.bills >= ? AND b.billed - COALESCE(f.refunded, 0) >= ? THEN \'champions\' WHEN b.bills >= ? THEN \'loyal\' ELSE \'active\' END',
            [$this->since($rules['new_days']), $this->since($rules['lost_days']), $this->since($rules['risk_days']), $this->since($rules['attention_days']),
                $rules['champion_bills'], $rules['champion_spend'], $rules['loyal_bills']]];
    }

    /** A bill before this moment was made $days or more days ago; one from it on is newer. */
    private function since(int $days): string
    {
        return BusinessDay::start(Carbon::parse(BusinessDay::today())->subDays($days - 1))->toDateTimeString();
    }

    /** The business date of a UTC time. */
    private function day(string $value): Carbon
    {
        return Carbon::parse(Carbon::parse($value, 'UTC')->setTimezone(BusinessDay::tz())->toDateString());
    }
}
