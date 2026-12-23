<?php

namespace App\Services\Dashboards;

use App\Services\Crm\CustomerAnalyser;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CrmDashboardService
{
    public function __construct(private readonly CustomerAnalyser $analyser) {}

    /**
     * Resolve store / company filtering for the authenticated user.
     */
    protected function resolveStoreId(array $filters, $user): ?int
    {
        $role = strtolower((string) ($user->role ?? ''));
        $isSuperAdmin = in_array($role, ['super_admin', 'superadmin'], true);

        if (! empty($filters['warehouse_id']) || ! empty($filters['store_id'])) {
            $requestedStoreId = (int) ($filters['warehouse_id'] ?? $filters['store_id']);
            if ($isSuperAdmin) {
                return $requestedStoreId;
            }

            return (int) ($user?->store_id ?: $user?->company_id ?: $requestedStoreId);
        }

        if (! $isSuperAdmin) {
            return (int) ($user?->store_id ?: $user?->company_id ?: 0) ?: null;
        }

        return null;
    }

    /**
     * Resolve date range bounds.
     */
    protected function resolveDateRange(array $filters): array
    {
        $from = ! empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : null;
        $to = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : null;

        return [$from, $to];
    }

    /**
     * Consolidated CRM Dashboard Payload
     */
    public function getDashboardData(array $filters, $user): array
    {
        $storeId = $this->resolveStoreId($filters, $user);
        [$from, $to] = $this->resolveDateRange($filters);

        $summary = $this->getSummary($storeId, $from, $to);
        $actionRequired = $this->getActionRequired($storeId, $from, $to);
        $segmentation = $this->getCustomerSegmentation($storeId);
        $orderStatusBreakdown = $this->getOrderStatusBreakdown($storeId, $from, $to);
        $topCustomers = $this->getTopCustomers($storeId, 5);
        $recentOrders = $this->getRecentOrders($storeId, 10);
        $upcomingEvents = $this->getUpcomingCustomerEvents(7);
        $timelineChart = $this->getCrmTimelineChart($storeId, $from, $to);
        $performance = $this->getPerformanceMetrics($storeId, $from, $to);

        return [
            'summary' => $summary,
            'action_required' => $actionRequired,
            'segmentation' => $segmentation,
            'order_breakdown' => $orderStatusBreakdown,
            'top_customers' => $topCustomers,
            'recent_orders' => $recentOrders,
            'upcoming_events' => $upcomingEvents,
            'charts' => [
                'timeline' => $timelineChart,
            ],
            'performance' => $performance,
            'last_updated' => Carbon::now()->toIso8601String(),
        ];
    }

    /**
     * Primary Summary KPI Cards
     */
    public function getSummary(?int $storeId, ?Carbon $from, ?Carbon $to): array
    {
        // 1. Customers Count
        $totalCustomers = StoreQuery::table('customers')->count();
        $activeCustomers = StoreQuery::table('customers')->where('is_active', true)->count();

        $newCustQuery = StoreQuery::table('customers');
        if ($from && $to) {
            $newCustQuery->whereBetween('created_at', BusinessDay::range($from, $to));
        } else {
            $newCustQuery->whereMonth('created_at', Carbon::now()->month)->whereYear('created_at', Carbon::now()->year);
        }
        $newCustomers = $newCustQuery->count();

        // 2. Customer Orders Aggregation
        $ordersQuery = StoreQuery::table('customer_orders');
        if ($storeId) {
            $ordersQuery->where('store_id', $storeId);
        }
        if ($from && $to) {
            $ordersQuery->whereBetween('order_date', [$from->toDateString(), $to->toDateString()]);
        }

        $ordersAgg = (clone $ordersQuery)->selectRaw('
            COUNT(*) as total_orders,
            COALESCE(SUM(total_amount), 0) as total_order_value,
            COALESCE(SUM(advance_paid), 0) as advance_received,
            COALESCE(SUM(balance_due), 0) as balance_receivable,
            COALESCE(AVG(total_amount), 0) as avg_order_value
        ')->first();

        // 3. Customer Receivables / Outstanding balance
        $totalReceivables = (float) StoreQuery::table('customers')->sum('current_balance');
        $customersWithDues = StoreQuery::table('customers')->where('current_balance', '>', 0)->count();

        // 4. Loyalty Program
        $totalLoyaltyPoints = (float) StoreQuery::table('customers')->sum('loyalty_points');
        $loyaltyMembersCount = StoreQuery::table('customers')->where('loyalty_points', '>', 0)->count();
        // 'REDEEM' (uppercase) is the real type value LoyaltyTransaction rows use
        // (see PosSaleController's EARN write and CustomerController's redemption
        // queries) -- this previously read 'redeemed' and so always summed to 0.
        $totalPointsRedeemed = (float) StoreQuery::table('loyalty_transactions')->where('type', 'REDEEM')->sum('points');

        return [
            'total_customers' => $totalCustomers,
            'active_customers' => $activeCustomers,
            'new_customers' => $newCustomers,
            'total_orders' => (int) ($ordersAgg->total_orders ?? 0),
            'total_order_value' => (float) ($ordersAgg->total_order_value ?? 0),
            'advance_received' => (float) ($ordersAgg->advance_received ?? 0),
            'balance_receivable' => (float) ($ordersAgg->balance_receivable ?? 0),
            'avg_order_value' => (float) ($ordersAgg->avg_order_value ?? 0),
            'total_receivables' => $totalReceivables,
            'customers_with_dues' => $customersWithDues,
            'total_loyalty_points' => $totalLoyaltyPoints,
            'loyalty_members_count' => $loyaltyMembersCount,
            'total_points_redeemed' => $totalPointsRedeemed,
        ];
    }

    /**
     * Action Required Attention Section
     */
    public function getActionRequired(?int $storeId, ?Carbon $from, ?Carbon $to): array
    {
        $todayStr = Carbon::today()->toDateString();

        // 1. Orders Overdue / Due Today for Delivery
        $overdueOrdersCount = StoreQuery::table('customer_orders')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereDate('delivery_date', '<=', $todayStr)
            ->whereNotIn('status', ['delivered', 'completed', 'cancelled'])
            ->count();

        // 2. Pending Balance on Ready Orders
        $readyPendingBalance = StoreQuery::table('customer_orders')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->where('balance_due', '>', 0)
            ->whereIn('status', ['ready', 'confirmed', 'ready_for_delivery'])
            ->count();

        // 3. Customers Over Credit Limit
        $overCreditLimitCount = StoreQuery::table('customers')
            ->where('credit_limit', '>', 0)
            ->whereRaw('current_balance > credit_limit')
            ->count();

        // 4. Unconfirmed / Draft Orders
        $draftOrdersCount = StoreQuery::table('customer_orders')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereIn('status', ['draft', 'pending'])
            ->count();

        // 5. Birthdays / Anniversaries Today
        $celebrationsToday = $this->analyser->celebrations(1)->count();

        // 6. High Points Inactive Customers (> 500 pts, no order in 60 days)
        $inactivePointsMembers = StoreQuery::table('customers')
            ->where('loyalty_points', '>=', 500)
            ->where('is_active', true)
            ->count();

        return [
            [
                'key' => 'orders_due_today',
                'label' => 'Orders Due for Delivery',
                'count' => $overdueOrdersCount,
                'severity' => 'critical',
                'color' => 'red',
                'route' => '/crm/customer-orders',
                'filter_param' => 'delivery_filter=due_today',
            ],
            [
                'key' => 'over_credit_limit',
                'label' => 'Credit Limit Exceeded',
                'count' => $overCreditLimitCount,
                'severity' => 'critical',
                'color' => 'red',
                'route' => '/crm/customer',
                'filter_param' => 'filter=over_limit',
            ],
            [
                'key' => 'ready_pending_balance',
                'label' => 'Balance Due (Ready Orders)',
                'count' => $readyPendingBalance,
                'severity' => 'warning',
                'color' => 'orange',
                'route' => '/crm/customer-orders',
                'filter_param' => 'status=ready&has_balance=true',
            ],
            [
                'key' => 'draft_orders',
                'label' => 'Unconfirmed Orders',
                'count' => $draftOrdersCount,
                'severity' => 'warning',
                'color' => 'orange',
                'route' => '/crm/customer-orders',
                'filter_param' => 'status=pending',
            ],
            [
                'key' => 'celebrations_today',
                'label' => 'Birthdays / Anniversaries',
                'count' => $celebrationsToday,
                'severity' => 'info',
                'color' => 'yellow',
                'route' => '/crm/customer',
                'filter_param' => 'event=today',
            ],
            [
                'key' => 'loyalty_club_members',
                'label' => 'Loyalty Club Members',
                'count' => $inactivePointsMembers,
                'severity' => 'info',
                'color' => 'yellow',
                'route' => '/crm/loyalty-management',
                'filter_param' => 'min_points=500',
            ],
        ];
    }

    /** Customer groups, by the same rules as the CRM Analyser page. */
    public function getCustomerSegmentation(?int $storeId): array
    {
        return $this->analyser->groups($this->analyser->rules($this->rulesStore($storeId)), $storeId);
    }

    /** The store whose group rules apply: the selected store, else the filtered one; none when looking at all stores. */
    private function rulesStore(?int $storeId): ?int
    {
        return ((int) request()->attributes->get('store_context_id', 0)) ?: $storeId;
    }

    /**
     * Orders Breakdown by Status
     */
    public function getOrderStatusBreakdown(?int $storeId, ?Carbon $from, ?Carbon $to): array
    {
        $query = StoreQuery::table('customer_orders')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->when($from && $to, fn ($q) => $q->whereBetween('order_date', [$from->toDateString(), $to->toDateString()]));

        $pending = (clone $query)->whereIn('status', ['pending', 'draft'])->count();
        $confirmed = (clone $query)->where('status', 'confirmed')->count();
        $inProgress = (clone $query)->where('status', 'in_progress')->count();
        $ready = (clone $query)->whereIn('status', ['ready', 'ready_for_delivery'])->count();
        $delivered = (clone $query)->whereIn('status', ['delivered', 'completed'])->count();
        $cancelled = (clone $query)->where('status', 'cancelled')->count();

        return [
            'pending' => $pending,
            'confirmed' => $confirmed,
            'in_progress' => $inProgress,
            'ready' => $ready,
            'delivered' => $delivered,
            'cancelled' => $cancelled,
        ];
    }

    /** Customers who spent the most: their POS bills less refunds, as on the CRM Analyser page. */
    public function getTopCustomers(?int $storeId, int $limit = 5): array
    {
        return $this->analyser->customers($this->analyser->rules($this->rulesStore($storeId)), $storeId)
            ->orderByDesc('spent')->limit($limit)->get()
            ->map(fn ($customer) => [
                'id' => $customer->id, 'name' => $customer->name, 'code' => $customer->code, 'phone' => $customer->phone ?: '-',
                'loyalty_points' => $customer->loyalty_points, 'current_balance' => $customer->current_balance,
                'orders_count' => (int) $customer->bills, 'total_spent' => round((float) $customer->spent, 2),
            ])->all();
    }

    /**
     * Recent Customer Orders Stream
     */
    public function getRecentOrders(?int $storeId, int $limit = 10): array
    {
        $orders = StoreQuery::table('customer_orders')
            ->leftJoin('customers', 'customer_orders.customer_id', '=', 'customers.id')
            ->when($storeId, fn ($q) => $q->where('customer_orders.store_id', $storeId))
            ->select([
                'customer_orders.id',
                'customer_orders.order_no',
                'customer_orders.order_date',
                'customer_orders.delivery_date',
                DB::raw('customer_orders.total_amount as net_amount'),
                'customer_orders.advance_paid',
                'customer_orders.balance_due',
                'customer_orders.status',
                DB::raw('COALESCE(customers.name, "-") as customer_name'),
                DB::raw('COALESCE(customers.phone, "-") as customer_phone'),
            ])
            ->orderByDesc('customer_orders.id')
            ->limit($limit)
            ->get();

        return $orders->toArray();
    }

    /** Birthdays and anniversaries from today for the next $daysAhead days, soonest first. */
    public function getUpcomingCustomerEvents(int $daysAhead = 7): array
    {
        return $this->analyser->celebrations($daysAhead)->take(10)->map(fn ($row) => [
            'id' => $row['customer_id'], 'name' => $row['name'], 'phone' => $row['phone'] ?: '-', 'event_type' => $row['event'],
            'event_date' => Carbon::parse($row['date'])->format('M d'), 'points' => $row['points'],
        ])->all();
    }

    /**
     * Timeline Chart (Daily New Customers & Orders)
     */
    public function getCrmTimelineChart(?int $storeId, ?Carbon $from, ?Carbon $to): array
    {
        $startDate = $from ?: Carbon::today()->subDays(6);
        $endDate = $to ?: Carbon::today();

        $days = [];
        $current = clone $startDate;
        while ($current->lte($endDate)) {
            $dateStr = $current->toDateString();
            $days[$dateStr] = [
                'date' => $current->format('M d'),
                'raw_date' => $dateStr,
                'new_customers' => 0,
                'orders_count' => 0,
                'order_amount' => 0,
            ];
            $current->addDay();
        }

        // New customers count
        $custs = StoreQuery::table('customers')
            ->whereBetween('created_at', BusinessDay::range($startDate->startOfDay(), $endDate->endOfDay()))
            ->selectRaw(BusinessDay::dateSql('created_at').' as d, COUNT(*) as c')
            ->groupBy(DB::raw(BusinessDay::dateSql('created_at')))
            ->get();

        foreach ($custs as $c) {
            if (isset($days[$c->d])) {
                $days[$c->d]['new_customers'] = (int) $c->c;
            }
        }

        // Customer orders count & amount
        $orders = StoreQuery::table('customer_orders')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereBetween('order_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->selectRaw('DATE(order_date) as d, COUNT(*) as c, COALESCE(SUM(total_amount), 0) as amount')
            ->groupBy(DB::raw('DATE(order_date)'))
            ->get();

        foreach ($orders as $o) {
            if (isset($days[$o->d])) {
                $days[$o->d]['orders_count'] = (int) $o->c;
                $days[$o->d]['order_amount'] = (float) $o->amount;
            }
        }

        return array_values($days);
    }

    /**
     * Operational Performance Metrics. loyalty_redemption_rate and
     * customer_retention_rate were previously hardcoded string constants
     * ('34.8%'/'89.4%') -- both now computed from real data.
     * order_conversion_rate stays customer_orders-based (delivered/completed
     * over total) since custom-order conversion genuinely is about that table.
     */
    public function getPerformanceMetrics(?int $storeId, ?Carbon $from, ?Carbon $to): array
    {
        $totalDelivered = StoreQuery::table('customer_orders')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->where('status', 'delivered')
            ->count();

        $onTimeDelivered = StoreQuery::table('customer_orders')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->where('status', 'delivered')
            ->whereRaw('updated_at <= delivery_date')
            ->count();

        $deliveryRate = $totalDelivered > 0 ? round(($onTimeDelivered / $totalDelivered) * 100, 1) : 0;

        $totalOrders = StoreQuery::table('customer_orders')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->count();
        $convertedOrders = StoreQuery::table('customer_orders')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereIn('status', ['delivered', 'completed'])
            ->count();
        $conversionRate = $totalOrders > 0 ? round(($convertedOrders / $totalOrders) * 100, 1) : 0;

        // Real (as opposed to 'redeemed', a type value the app never actually
        // writes -- see getSummary()) -- points redeemed vs. points earned in
        // the same window.
        $pointsQuery = fn ($type) => StoreQuery::table('loyalty_transactions')
            ->where('type', $type)
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', BusinessDay::range($from, $to)));
        $pointsEarned = (float) $pointsQuery('EARN')->sum('points');
        $pointsRedeemed = (float) $pointsQuery('REDEEM')->sum('points');
        $redemptionRate = $pointsEarned > 0 ? round(($pointsRedeemed / $pointsEarned) * 100, 1) : 0;

        // Cohort-lite retention: of the customers who bought in the period
        // immediately before this one, what fraction bought again in this one.
        $periodTo = $to ? $to->copy() : Carbon::now();
        $periodFrom = $from ? $from->copy() : $periodTo->copy()->subDays(30);
        $periodLengthDays = max(1, $periodFrom->diffInDays($periodTo));
        $prevTo = $periodFrom->copy()->subSecond();
        $prevFrom = $prevTo->copy()->subDays($periodLengthDays);

        $prevCustomerIds = StoreQuery::table('pos_sales')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereNotNull('customer_id')
            ->whereNotIn('status', CustomerAnalyser::NOT_SALES)
            ->whereBetween('sale_date', BusinessDay::range($prevFrom, $prevTo))
            ->distinct()
            ->pluck('customer_id');

        $retainedCount = $prevCustomerIds->isEmpty() ? 0 : StoreQuery::table('pos_sales')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereIn('customer_id', $prevCustomerIds)
            ->whereNotIn('status', CustomerAnalyser::NOT_SALES)
            ->whereBetween('sale_date', BusinessDay::range($periodFrom, $periodTo))
            ->distinct()
            ->count('customer_id');

        $retentionRate = $prevCustomerIds->isNotEmpty() ? round(($retainedCount / $prevCustomerIds->count()) * 100, 1) : 0;

        return [
            'on_time_delivery_rate' => "{$deliveryRate}%",
            'loyalty_redemption_rate' => "{$redemptionRate}%",
            'customer_retention_rate' => "{$retentionRate}%",
            'order_conversion_rate' => "{$conversionRate}%",
        ];
    }
}
