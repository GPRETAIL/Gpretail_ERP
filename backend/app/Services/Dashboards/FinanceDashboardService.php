<?php

namespace App\Services\Dashboards;

use App\Models\Store;
use App\Services\Accounting\SupplierDues;
use App\Services\Sales\DealerBalances;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Finance tab of the main Dashboard -- sibling to the other dashboard
 * services. Payables/receivables are point-in-time balances (like Warehouse's
 * stock valuation); payments/purchases made are date-ranged activity (like
 * Sales). suppliers.current_balance and customers.current_balance are
 * denormalized cache columns this dataset never populated (both read 0 for
 * every row) -- payables/receivables here are computed directly from
 * transaction totals instead, the same "don't trust a stale cached column"
 * standard CrmDashboardService's fix applied to loyalty redemption.
 */
class FinanceDashboardService
{
    protected function resolveDateRange(array $filters): array
    {
        $from = ! empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : null;
        $to = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : null;

        return [$from, $to];
    }

    public function getDashboardData(array $filters, $user): array
    {
        $storeId = DashboardFigures::storeId($filters);
        [$from, $to] = $this->resolveDateRange($filters);

        $summary = $this->getSummary($storeId, $from, $to);
        $actionRequired = $this->getActionRequired($storeId);
        $breakdown = $this->getFinanceBreakdown($storeId, $from, $to);
        $topPayables = $this->getTopOutstandingSuppliers($storeId, 10);
        $dealerOutstanding = $this->getDealerOutstanding($storeId);
        $recentPayments = $this->getRecentSupplierPayments($storeId, 10);
        $trendChart = $this->getPurchasePaymentTrendChart($storeId, $from, $to);
        $stores = DashboardFigures::stores($user);

        return [
            'summary' => $summary,
            'action_required' => $actionRequired,
            'breakdown' => $breakdown,
            'top_payables' => $topPayables,
            'dealer_outstanding' => $dealerOutstanding,
            'recent_payments' => $recentPayments,
            'charts' => [
                'purchase_payment_trend' => $trendChart,
            ],
            'stores' => $stores,
            'active_store_id' => $storeId,
            'last_updated' => Carbon::now()->toIso8601String(),
        ];
    }

    /**
     * Primary Summary KPI Cards
     */
    public function getSummary(?int $storeId, ?Carbon $from, ?Carbon $to): array
    {
        // The figures of Finance > Payable and Receivable: every bill, opening balance, return and payment is in the accounts.
        $figures = app(DashboardFigures::class);
        $payable = $figures->owed('payable', $storeId);
        $receivable = $figures->owed('receivable', $storeId);

        $paymentsRange = StoreQuery::table('supplier_payments')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->when($from && $to, fn ($q) => $q->whereBetween('payment_date', [$from, $to]))
            ->sum('amount');

        $purchaseValueRange = (float) StoreQuery::table('direct_purchases')
            ->when($storeId, fn ($q) => $q->where(fn ($sq) => $sq->where('store_id', $storeId)->orWhere('company_id', $storeId)))
            ->when($from && $to, fn ($q) => $q->whereBetween('purchase_date', [$from->toDateString(), $to->toDateString().' 23:59:59']))
            ->sum('total_amount')
            + (float) StoreQuery::table('purchase_invoices')
                ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
                ->when($from && $to, fn ($q) => $q->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString().' 23:59:59']))
                ->sum('grand_total');

        return [
            'payables_outstanding' => $payable,
            'receivables_outstanding' => $receivable,
            'payments_made_range' => (float) $paymentsRange,
            'purchase_value_range' => $purchaseValueRange,
            'net_position' => round($receivable - $payable, 2),
        ];
    }

    /**
     * Action Required: accounts payable/receivable follow-ups.
     */
    public function getActionRequired(?int $storeId): array
    {
        $overdueThreshold = Carbon::today(BusinessDay::tz())->subDays(30);

        // Purchase invoices, direct purchases and opening bills, less payments and returns, by the due date saved on them.
        $bills = app(SupplierDues::class)->open($storeId);
        $overduePayables = $bills->filter(fn ($bill) => SupplierDues::overdue($bill->due_date, $bill->bill_date))->count();
        $unpaidInvoices = $bills->count();

        $customersOverLimit = StoreQuery::table('customers')
            ->where('credit_limit', '>', 0)
            ->whereRaw('current_balance > credit_limit')
            ->count();

        // Dealer invoices with money still due (they are never "pending": the old count was always 0).
        $unpaidDealerInvoices = $this->getDealerOutstanding($storeId)['invoices'];

        $overdueCredit = StoreQuery::table('pos_sales')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->where('is_credit', true)
            ->whereRaw('grand_total > paid_amount')
            ->where('sale_date', '<', BusinessDay::start($overdueThreshold))
            ->count();

        return [
            [
                'key' => 'overdue_payables',
                'label' => 'Overdue Supplier Bills',
                'count' => $overduePayables,
                'severity' => 'critical',
                'color' => 'red',
                'route' => '/warehouse/direct-purchase',
                'filter_param' => 'filter=overdue_payment',
            ],
            [
                'key' => 'customers_over_limit',
                'label' => 'Customers Over Credit Limit',
                'count' => $customersOverLimit,
                'severity' => 'critical',
                'color' => 'red',
                'route' => '/crm/customer',
                'filter_param' => 'filter=over_limit',
            ],
            [
                'key' => 'unpaid_invoices',
                'label' => 'Unpaid Supplier Bills',
                'count' => $unpaidInvoices,
                'severity' => 'warning',
                'color' => 'orange',
                'route' => '/warehouse/invoice',
                'filter_param' => 'filter=unpaid',
            ],
            [
                'key' => 'overdue_credit_sales',
                'label' => 'Overdue Credit Sales (30+ days)',
                'count' => $overdueCredit,
                'severity' => 'warning',
                'color' => 'orange',
                'route' => '/sales/pos-sales',
                'filter_param' => 'filter=overdue_credit',
            ],
            [
                'key' => 'unpaid_dealer_invoices',
                'label' => 'Dealer Invoices with Dues',
                'count' => $unpaidDealerInvoices,
                'severity' => 'info',
                'color' => 'yellow',
                'route' => '/sales/dealer-receipt',
                'filter_param' => '',
            ],
        ];
    }

    /**
     * Finance Overview tiles: Payables / Receivables / Payments / Purchases / Credit Sales
     */
    public function getFinanceBreakdown(?int $storeId, ?Carbon $from, ?Carbon $to): array
    {
        $summary = $this->getSummary($storeId, $from, $to);

        $creditSales = StoreQuery::table('pos_sales')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->when($from && $to, fn ($q) => $q->whereBetween('sale_date', BusinessDay::range($from, $to)))
            ->where('is_credit', true)
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(grand_total), 0) as amount')
            ->first();

        return [
            'payables' => ['amount' => $summary['payables_outstanding'], 'label' => 'Payables Outstanding'],
            'receivables' => ['amount' => $summary['receivables_outstanding'], 'label' => 'Receivables Outstanding'],
            'payments_made' => ['amount' => $summary['payments_made_range'], 'label' => 'Payments Made'],
            'purchases' => ['amount' => $summary['purchase_value_range'], 'label' => 'Purchase Value'],
            'credit_sales' => ['amount' => (float) ($creditSales->amount ?? 0), 'count' => (int) ($creditSales->count ?? 0), 'label' => 'Credit Sales'],
        ];
    }

    /**
     * Suppliers with the largest outstanding payable balance.
     */
    public function getTopOutstandingSuppliers(?int $storeId, int $limit = 10): array
    {
        return app(SupplierDues::class)->open($storeId)->groupBy(fn ($bill) => $bill->supplier_id ?: $bill->supplier_name)
            ->map(fn ($bills) => [
                'supplier_id' => (int) $bills->first()->supplier_id,
                'supplier_name' => $bills->first()->supplier_name ?: 'Unknown',
                'bills' => $bills->count(),
                'outstanding' => round($bills->sum('balance'), 2),
            ])->sortByDesc('outstanding')->take($limit)->values()->all();
    }

    /**
     * What dealers owe on dealer invoices (Services/Sales/DealerBalances): total, ageing by invoice date and the top
     * dealers. For one store, or every store the user is looking at.
     *
     * @return array{total_due: float, invoices: int, ageing: list<array{label: string, amount: float, invoices: int}>, top_dealers: list<array<string, mixed>>}
     */
    public function getDealerOutstanding(?int $storeId, int $limit = 5): array
    {
        $storeIds = $storeId ? [$storeId] : array_map('intval', (array) request()->attributes->get('store_context_ids', []));
        $open = collect();
        foreach ($storeIds as $id) {
            $open = $open->concat(app(DealerBalances::class)->open($id));
        }
        $buckets = [[0, 30, '0–30 days'], [31, 60, '31–60 days'], [61, 90, '61–90 days'], [91, null, '90+ days']];
        // Invoice dates are business (shop) dates; the app clock runs in UTC.
        $today = Carbon::today(config('app.business_timezone'))->setTimezone(config('app.timezone'))->startOfDay();
        $age = fn ($date) => max(0, (int) Carbon::parse($date)->startOfDay()->diffInDays($today, false));
        $ageing = array_map(function ($bucket) use ($open, $age) {
            $rows = $open->filter(function ($invoice) use ($bucket, $age) {
                $days = $age($invoice['invoice_date']);

                return $days >= $bucket[0] && ($bucket[1] === null || $days <= $bucket[1]);
            });

            return ['label' => $bucket[2], 'amount' => round($rows->sum('balance'), 2), 'invoices' => $rows->count()];
        }, $buckets);

        return [
            'total_due' => round($open->sum('balance'), 2),
            'invoices' => $open->count(),
            'ageing' => $ageing,
            'top_dealers' => $open->groupBy('customer_id')->map(fn ($rows, $id) => [
                'customer_id' => (int) $id, 'customer_name' => $rows->first()['customer_name'] ?? 'Dealer', 'invoices' => $rows->count(),
                'due' => round($rows->sum('balance'), 2), 'oldest_days' => $age($rows->min('invoice_date')),
            ])->sortByDesc('due')->take($limit)->values()->all(),
        ];
    }

    /**
     * Recent supplier payments
     */
    public function getRecentSupplierPayments(?int $storeId, int $limit = 10): array
    {
        $rows = StoreQuery::table('supplier_payments as sp')
            ->leftJoin('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->when($storeId, fn ($q) => $q->where('sp.store_id', $storeId))
            ->select([
                'sp.id',
                'sp.payment_no',
                'sp.payment_date',
                'sp.amount',
                'sp.payment_mode',
                DB::raw('COALESCE(s.name, "-") as supplier_name'),
            ])
            ->orderByDesc('sp.id')
            ->limit($limit)
            ->get();

        return $rows->toArray();
    }

    /**
     * Purchases vs Payments Made daily timeline
     */
    public function getPurchasePaymentTrendChart(?int $storeId, ?Carbon $from, ?Carbon $to): array
    {
        $startDate = $from ?: Carbon::today()->subDays(6);
        $endDate = $to ?: Carbon::today();

        $days = [];
        $current = $startDate->copy();
        while ($current->lte($endDate)) {
            $dateStr = $current->toDateString();
            $days[$dateStr] = [
                'date' => $current->format('M d'),
                'raw_date' => $dateStr,
                'purchases' => 0,
                'payments' => 0,
            ];
            $current->addDay();
        }

        $purchases = StoreQuery::table('direct_purchases')
            ->when($storeId, fn ($q) => $q->where(fn ($sq) => $sq->where('store_id', $storeId)->orWhere('company_id', $storeId)))
            ->whereBetween('purchase_date', [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()])
            ->selectRaw('DATE(purchase_date) as d, COALESCE(SUM(total_amount), 0) as amount')
            ->groupBy(DB::raw('DATE(purchase_date)'))
            ->get();

        foreach ($purchases as $row) {
            if (isset($days[$row->d])) {
                $days[$row->d]['purchases'] = (float) $row->amount;
            }
        }

        $payments = StoreQuery::table('supplier_payments')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereBetween('payment_date', [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()])
            ->selectRaw('DATE(payment_date) as d, COALESCE(SUM(amount), 0) as amount')
            ->groupBy(DB::raw('DATE(payment_date)'))
            ->get();

        foreach ($payments as $row) {
            if (isset($days[$row->d])) {
                $days[$row->d]['payments'] = (float) $row->amount;
            }
        }

        return array_values($days);
    }
}
