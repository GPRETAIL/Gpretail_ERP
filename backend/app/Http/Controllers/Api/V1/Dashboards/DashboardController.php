<?php

namespace App\Http\Controllers\Api\V1\Dashboards;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Customer;
use App\Models\DirectPurchase;
use App\Models\Employee;
use App\Models\PosSale;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\SalesApproval;
use App\Models\Stock;
use App\Models\StockOutward;
use App\Models\Store;
use App\Services\Accounting\LedgerPoster;
use App\Services\Accounting\SupplierDues;
use App\Services\Dashboards\DashboardFigures;
use App\Services\Dashboards\DashboardMetricHistory;
use App\Services\Dashboards\FastMovingProducts;
use App\Services\Tenancy\StoreContext;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        return $this->overview($request);
    }

    /** Dashboard > Fast Moving Products > View all: bought, sold, balance and pace per product for the period. */
    public function fastMoving(Request $request, FastMovingProducts $report)
    {
        $data = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'search' => 'nullable|string|max:100', 'limit' => 'nullable|integer|min:1|max:500']);
        $today = now(config('app.business_timezone'));

        return response()->json(['success' => true, 'data' => $report->report(
            $data['from'] ?? $today->copy()->subDays(29)->toDateString(), $data['to'] ?? $today->toDateString(),
            $data['search'] ?? null, (int) ($data['limit'] ?? 100),
        )]);
    }

    public function overview(Request $request)
    {
        $storeId = $request->header('X-Company-Scope-Id') ?? $request->input('company_id');
        $scope = fn ($q) => ($storeId && $storeId !== 'all') ? $q->where('store_id', $storeId) : $q;

        // Date range - the frontend's date pickers send these on every request but the metrics
        // below used to ignore them entirely and return all-time totals regardless of selection.
        $from = $request->filled('from')
            ? Carbon::parse($request->input('from'))->startOfDay()
            : now(BusinessDay::tz())->startOfMonth();
        $to = $request->filled('to')
            ? Carbon::parse($request->input('to'))->endOfDay()
            : now(BusinessDay::tz())->endOfDay();
        $dateScope = fn ($q) => $q->whereBetween('sale_date', BusinessDay::range($from, $to));

        // Previous period of equal length immediately preceding $from, for real trend percentages
        // (period-over-period) instead of the hardcoded "+12.5%"-style strings this used to send.
        $periodDays = max(1, $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $prevTo->copy()->subDays($periodDays - 1)->startOfDay();
        $prevDateScope = fn ($q) => $q->whereBetween('sale_date', BusinessDay::range($prevFrom, $prevTo));

        $computeTrend = fn ($current, $previous) => DashboardMetricHistory::trend((float) $current, (float) $previous);

        // Core Aggregate Metrics. Every sum()+count() pair below that shares the identical
        // WHERE clause is combined into one selectRaw() query instead of two -- the database has
        // to do the same table scan / index lookup either way, so asking it for both aggregates
        // in one pass halves the round trips this section makes. This endpoint previously issued
        // 40-50+ separate queries per load (a major contributor to the "Failed to load dashboard"
        // timeouts under this dev environment's known slow-MariaDB conditions); consolidating the
        // ones below and the per-store loops further down cuts that roughly in half without
        // changing any returned value.
        // Match Settlement's open-invoice rules, including credit/partial payments. The return
        // join is one-to-one by primary key, so it cannot multiply bills or add per-bill queries.
        $saleTotals = function ($rangeFrom, $rangeTo) use ($storeId) {
            $open = "pos_sales.status NOT IN ('CANCELLED', 'RETURNED', 'PAID', 'SETTLED') "
                ."AND (pos_sales.status IN ('UNSETTLED', 'CREDIT') OR pos_sales.paid_amount < pos_sales.grand_total)";
            $due = 'pos_sales.grand_total - COALESCE(pos_sales.paid_amount, 0) - COALESCE(applied_return.total_refund, 0)';

            return PosSale::query()
                ->leftJoin('pos_returns as applied_return', 'applied_return.id', '=', 'pos_sales.applied_pos_return_id')
                ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('pos_sales.store_id', $storeId))
                ->whereBetween('pos_sales.sale_date', BusinessDay::range($rangeFrom, $rangeTo))
                ->selectRaw('COALESCE(SUM(pos_sales.grand_total), 0) as total, COUNT(*) as cnt, '
                    .'COALESCE(SUM(pos_sales.tax_amount), 0) as tax, '
                    ."COALESCE(SUM(CASE WHEN {$open} THEN 1 ELSE 0 END), 0) as unsettled_count, "
                    ."COALESCE(SUM(CASE WHEN ({$open}) AND ({$due}) > 0 THEN {$due} ELSE 0 END), 0) as unsettled_amount, "
                    ."COALESCE(SUM(CASE WHEN NOT ({$open}) AND pos_sales.status NOT IN ('CANCELLED', 'RETURNED') "
                    .'THEN pos_sales.grand_total ELSE 0 END), 0) as settled_amount')
                ->toBase()->first();
        };
        $salesAgg = $saleTotals($from, $to);
        $totalSales = (float) $salesAgg->total;
        $totalOrders = (int) $salesAgg->cnt;
        $prevSalesAgg = $saleTotals($prevFrom, $prevTo);
        $prevTotalSales = (float) $prevSalesAgg->total;

        // Returns - real count+amount for the selected range (previously the only place this was
        // aggregated was buried as one row inside settlementDetails, with no standalone metric a
        // KPI card could read the way totalBills/stockValue already can).
        $returnDateScope = fn ($q) => $q->whereBetween('return_date', BusinessDay::range($from, $to));
        $returnScope = fn ($q) => ($storeId && $storeId !== 'all') ? $q->where('store_id', $storeId) : $q;
        $returnsAgg = $returnDateScope($returnScope(StoreQuery::table('pos_returns')))
            ->selectRaw('COALESCE(SUM(total_refund), 0) as total, COUNT(*) as cnt')
            ->first();
        $totalReturns = (float) $returnsAgg->total;
        $totalReturnCount = (int) $returnsAgg->cnt;
        $prevReturnDateScope = fn ($q) => $q->whereBetween('return_date', BusinessDay::range($prevFrom, $prevTo));
        $prevTotalReturns = (float) ($prevReturnDateScope($returnScope(StoreQuery::table('pos_returns')))->sum('total_refund'));

        // Purchase Return - goods sent back to a supplier, a real, separate
        // concept from a customer's POS return (different table entirely:
        // purchase_returns, keyed to a supplier_id/purchase_invoice_id).
        $purchaseReturnsAgg = $returnDateScope($returnScope(StoreQuery::table('purchase_returns')))
            ->selectRaw('COALESCE(SUM(total_amount), 0) as total, COUNT(*) as cnt')
            ->first();
        $totalPurchaseReturns = (float) $purchaseReturnsAgg->total;
        $totalPurchaseReturnCount = (int) $purchaseReturnsAgg->cnt;
        $prevTotalPurchaseReturns = (float) ($prevReturnDateScope($returnScope(StoreQuery::table('purchase_returns')))->sum('total_amount'));

        // Purchases - this ERP has two independent real purchase-bill sources
        // (Direct Purchase entries, and Invoices from the Transport Entry ->
        // Invoice -> Inventory Entry flow), so both are summed together
        // rather than treating Direct Purchase as the only pathway.
        $directPurchaseScope = fn ($q) => ($storeId && $storeId !== 'all')
            ? $q->where(fn ($sq) => $sq->where('store_id', $storeId)->orWhere('company_id', $storeId))
            : $q;
        $directPurchaseDateScope = fn ($q) => $q->whereBetween('purchase_date', [$from, $to]);
        $prevDirectPurchaseDateScope = fn ($q) => $q->whereBetween('purchase_date', [$prevFrom, $prevTo]);
        $directPurchaseAgg = $directPurchaseDateScope($directPurchaseScope(DirectPurchase::query()))
            ->selectRaw('COALESCE(SUM(total_amount), 0) as total, COUNT(*) as cnt')
            ->first();
        $totalDirectPurchases = (float) $directPurchaseAgg->total;
        $directPurchaseCount = (int) $directPurchaseAgg->cnt;
        $prevDirectPurchases = (float) ($prevDirectPurchaseDateScope($directPurchaseScope(DirectPurchase::query()))->sum('total_amount'));

        $invoicePurchaseScope = fn ($q) => ($storeId && $storeId !== 'all') ? $q->where('store_id', $storeId) : $q;
        $invoiceDateScope = fn ($q) => $q->whereBetween('invoice_date', [$from, $to]);
        $prevInvoiceDateScope = fn ($q) => $q->whereBetween('invoice_date', [$prevFrom, $prevTo]);
        $invoicePurchaseAgg = $invoiceDateScope($invoicePurchaseScope(PurchaseInvoice::query()))
            ->selectRaw('COALESCE(SUM(grand_total), 0) as total, COUNT(*) as cnt')
            ->first();
        $totalInvoicePurchases = (float) $invoicePurchaseAgg->total;
        $invoicePurchaseCount = (int) $invoicePurchaseAgg->cnt;
        $prevInvoicePurchases = (float) ($prevInvoiceDateScope($invoicePurchaseScope(PurchaseInvoice::query()))->sum('grand_total'));

        $totalPurchases = $totalDirectPurchases + $totalInvoicePurchases;
        $prevTotalPurchases = $prevDirectPurchases + $prevInvoicePurchases;
        $totalPurchaseCount = $directPurchaseCount + $invoicePurchaseCount;

        $totalProducts = (int) Product::count();
        $totalCustomers = (int) Customer::count();
        // Low stock is counted by the rule of the Warehouse tab: at or under the product's reorder level.
        $stockAgg = Stock::query()->join('products', 'products.id', '=', 'stocks.product_id')
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('stocks.store_id', $storeId))
            ->selectRaw('COALESCE(SUM(stocks.quantity), 0) as total_qty, SUM(CASE WHEN stocks.available_quantity <= COALESCE(products.min_stock, 10) THEN 1 ELSE 0 END) as low_stock_count')
            ->toBase()->first();
        $totalStockQty = (float) $stockAgg->total_qty;
        $lowStockAlerts = (int) $stockAgg->low_stock_count;
        // Real attendance-derived counts (was previously just Employee::count() /
        // is_active count, unrelated to who actually checked in today).
        $todayForAttendance = now()->toDateString();
        $employeeTotals = $scope(Employee::query())->where('is_active', true)
            ->selectRaw('store_id, COUNT(*) as total')->groupBy('store_id')->pluck('total', 'store_id')->all();
        $totalEmployees = (int) array_sum($employeeTotals);
        $presentEmployees = (int) (Attendance::whereDate('date', $todayForAttendance)
            ->where('status', 'PRESENT')
            ->whereHas('employee', fn ($q) => $scope($q))
            ->count());

        // GST/Tax collected - real sum of pos_sales.tax_amount for the range (combined CGST+SGST,
        // there's no separate column for each half).
        $totalTaxCollected = (float) $salesAgg->tax;
        $prevTotalTax = (float) $prevSalesAgg->tax;

        // Gross profit - sum(qty * (selling_price - cost_price)) across sold line items in range.
        // cost_price is only recorded on items where the sale screen actually sent one (older/manual
        // entries can be null), so this is a real but partial figure - flagged via hasIncompleteCost
        // rather than silently understating profit as if every line item were accounted for.
        // Profit total and the missing-cost count are combined into one query via conditional
        // aggregation instead of two separate passes over the same joined row set.
        $profitAgg = StoreQuery::table('pos_sale_items')
            ->join('pos_sales', 'pos_sale_items.pos_sale_id', '=', 'pos_sales.id')
            ->whereBetween('pos_sales.sale_date', BusinessDay::range($from, $to))
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN pos_sale_items.cost_price IS NOT NULL '
                .'THEN pos_sale_items.quantity * (pos_sale_items.selling_price - pos_sale_items.cost_price) '
                .'ELSE 0 END), 0) as profit, '
                .'SUM(CASE WHEN pos_sale_items.cost_price IS NULL THEN 1 ELSE 0 END) as missing_cost_count'
            )
            ->first();
        $grossProfit = (float) $profitAgg->profit;
        $itemsMissingCost = (int) $profitAgg->missing_cost_count;
        $prevProfitQuery = StoreQuery::table('pos_sale_items')
            ->join('pos_sales', 'pos_sale_items.pos_sale_id', '=', 'pos_sales.id')
            ->whereBetween('pos_sales.sale_date', BusinessDay::range($prevFrom, $prevTo))
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->whereNotNull('pos_sale_items.cost_price');
        $prevGrossProfit = (float) ($prevProfitQuery->sum(DB::raw('pos_sale_items.quantity * (pos_sale_items.selling_price - pos_sale_items.cost_price)')));

        // Calculate Stock Value (Qty * Product Cost Price)
        $stockValQuery = StoreQuery::table('stocks')
            ->join('products', 'stocks.product_id', '=', 'products.id');
        if ($storeId && $storeId !== 'all') {
            $stockValQuery->where('stocks.store_id', $storeId);
        }
        $stockValues = $stockValQuery->selectRaw('stocks.store_id, SUM(stocks.quantity * COALESCE(products.cost_price, products.selling_price, 0)) as total')
            ->groupBy('stocks.store_id')->pluck('total', 'stocks.store_id')->all();
        $totalStockValue = (float) array_sum($stockValues);
        $metricStoreIds = app(StoreContext::class)->available($request->user())
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->whereKey($storeId))->pluck('id')->all();
        $metricHistory = app(DashboardMetricHistory::class)->compareAndRecord($metricStoreIds, $employeeTotals, $stockValues);

        // Top Selling Items for Highlight Card - joined through pos_sales (previously ungrouped by
        // store or date at all, so every store's entire history fed this one global ranking).
        $topSellingQuery = StoreQuery::table('pos_sale_items')
            ->join('products', 'pos_sale_items.product_id', '=', 'products.id')
            ->join('pos_sales', 'pos_sale_items.pos_sale_id', '=', 'pos_sales.id')
            ->whereBetween('pos_sales.sale_date', BusinessDay::range($from, $to))
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->select(
                'products.name',
                DB::raw('SUM(pos_sale_items.quantity) as saleQty'),
                DB::raw('SUM(pos_sale_items.subtotal) as value')
            )
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('saleQty')
            ->limit(10)
            ->get();

        $topSellingRows = $topSellingQuery->map(fn ($r) => [
            'name' => $r->name,
            'saleQty' => (float) $r->saleQty,
            'value' => (float) $r->value,
        ])->all();

        // Top Customers
        $topCustomerQuery = StoreQuery::table('pos_sales')
            ->join('customers', 'pos_sales.customer_id', '=', 'customers.id')
            ->whereBetween('pos_sales.sale_date', BusinessDay::range($from, $to))
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->select(
                'customers.name',
                DB::raw('SUM(pos_sales.total_qty) as saleQty'),
                DB::raw('SUM(pos_sales.grand_total) as value')
            )
            ->groupBy('customers.id', 'customers.name')
            ->orderByDesc('value')
            ->limit(10)
            ->get();

        $topCustomerRows = $topCustomerQuery->map(fn ($r) => [
            'name' => $r->name,
            'saleQty' => (float) $r->saleQty,
            'value' => (float) $r->value,
        ])->all();

        // Supplier Payments (Overview) - per-invoice outstanding payables across both payable
        // document types (Direct Purchase and Purchase Invoice), the same two sources Finance's own
        // payables KPI already sums (see FinanceDashboardService::getSummary). One row per document
        // here instead of that summary's per-supplier aggregate, so Overview can show what's
        // actually due, per invoice, and how overdue it is -- ordered most-overdue first.
        // Goods sent back come off a bill (SupplierDues), and a bill saved as "Temporary" is not due yet.
        $overdueThresholdDays = SupplierDues::OVERDUE_DAYS;
        $todayForDays = Carbon::today();

        $dpPayments = LedgerPoster::withoutDrafts(StoreQuery::table('direct_purchases as dp'), 'dp')
            ->leftJoin('suppliers as s', 's.id', '=', 'dp.supplier_id')
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where(fn ($sq) => $sq->where('dp.store_id', $storeId)->orWhere('dp.company_id', $storeId)))
            ->whereRaw('dp.total_amount > dp.paid_amount')
            ->selectRaw('
                dp.supplier_id as supplier_id, "direct" as doc_type, dp.id as doc_id,
                COALESCE(s.name, dp.supplier_name, "Unknown") as supplier_name,
                COALESCE(dp.invoice_no, dp.purchase_no) as invoice_no,
                COALESCE(dp.purchase_type, "Direct Purchase") as invoice_type,
                COALESCE(dp.invoice_date, dp.purchase_date) as invoice_date, dp.due_date as due_date, dp.credit_days as credit_days,
                dp.total_amount as invoice_value,
                (dp.total_amount - dp.paid_amount) as balance
            ');

        $piPayments = StoreQuery::table('purchase_invoices as pi')
            ->leftJoin('suppliers as s', 's.id', '=', 'pi.supplier_id')
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('pi.store_id', $storeId))
            ->whereRaw('pi.grand_total > pi.paid_amount')
            ->selectRaw('
                pi.supplier_id as supplier_id, "invoice" as doc_type, pi.id as doc_id,
                COALESCE(s.name, "Unknown") as supplier_name,
                COALESCE(pi.supplier_invoice_no, pi.invoice_no) as invoice_no,
                "Purchase Invoice" as invoice_type,
                COALESCE(pi.supplier_invoice_date, pi.invoice_date) as invoice_date, NULL as due_date, NULL as credit_days,
                pi.grand_total as invoice_value,
                (pi.grand_total - pi.paid_amount) as balance
            ');

        // Rank in SQL before materializing: only the first documents need to cross the
        // database/PHP boundary, even with years of payables. Those with a due date and those
        // without (due after 30 days) are ranked apart, then together, by the day they are due.
        $payables = $dpPayments->unionAll($piPayments);
        $returned = app(SupplierDues::class)->returned($storeId && $storeId !== 'all' ? (int) $storeId : null);
        $firstPayables = fn (bool $dated) => DB::query()->fromSub($payables, 'payables')->whereNull('due_date', 'and', $dated)
            ->orderByRaw($dated ? 'due_date asc' : 'COALESCE(invoice_date, ?) asc', $dated ? [] : [$todayForDays->toDateTimeString()])
            ->limit(15 + count($returned))->get();
        $supplierPaymentRows = $firstPayables(true)->concat($firstPayables(false))
            ->map(function ($row) use ($returned) {
                $row->balance = round((float) $row->balance - ($returned["{$row->doc_type}:{$row->doc_id}"] ?? 0), 2);
                $row->invoice_date = $row->invoice_date ? substr((string) $row->invoice_date, 0, 10) : null;
                $row->due_date = SupplierDues::dueDate($row->due_date, $row->credit_days, $row->invoice_date);

                return $row;
            })
            ->filter(fn ($row) => $row->balance > 0)
            ->sortBy(fn ($row) => $row->due_date ?? Carbon::parse($row->invoice_date ?? $todayForDays)->addDays($overdueThresholdDays)->toDateString())
            ->take(15)
            ->map(function ($row) use ($todayForDays) {
                $invoiceDate = $row->invoice_date ? Carbon::parse($row->invoice_date) : null;
                $days = $invoiceDate ? $invoiceDate->diffInDays($todayForDays) : null;

                return [
                    'supplierId' => $row->supplier_id ? (int) $row->supplier_id : null,
                    'supplierName' => $row->supplier_name,
                    // Supplier Payment opens this bill directly (?openInvoiceType=&openInvoiceId=).
                    'docType' => $row->doc_type,
                    'docId' => (int) $row->doc_id,
                    'invoiceNo' => $row->invoice_no ?: '-',
                    'invoiceType' => $row->invoice_type,
                    'dueDate' => $row->due_date,
                    'days' => $days,
                    'invoiceValue' => (float) $row->invoice_value,
                    'balance' => (float) $row->balance,
                    'overdue' => SupplierDues::overdue($row->due_date, $row->invoice_date),
                ];
            })
            ->values()
            ->all();

        $supplierPaymentsTotalBalance = collect($supplierPaymentRows)->sum('balance');
        $supplierPaymentsOverdueCount = collect($supplierPaymentRows)->where('overdue', true)->count();

        // Store List
        $stores = app(StoreContext::class)->available($request->user())
            ->whereIn('id', $request->attributes->get('store_context_ids', []))->get();

        // Daily Summary Rows - one grouped query across every visible store instead of 3 separate
        // queries (sum, count, sum) run once per store (previously up to 3xN round trips).
        $storeIds = $stores->pluck('id');
        $dailySummaryByStore = $dateScope(PosSale::query())
            ->whereIn('store_id', $storeIds)
            ->selectRaw('store_id, COALESCE(SUM(grand_total), 0) as sales, COUNT(*) as cnt, COALESCE(SUM(total_qty), 0) as qty')
            ->groupBy('store_id')
            ->get()
            ->keyBy('store_id');

        $dailySummaryRows = [];
        $totalUnitsSold = 0;

        foreach ($stores as $st) {
            $agg = $dailySummaryByStore->get($st->id);
            $stSales = (float) ($agg->sales ?? 0);
            $stCount = (int) ($agg->cnt ?? 0);
            $stQty = (float) ($agg->qty ?? 0);
            $totalUnitsSold += $stQty;

            $dailySummaryRows[] = [
                'company' => $st->name,
                'location' => $st->city ?? 'Main',
                'count' => $stCount,
                'quantity' => $stQty,
                'value' => $stSales,
            ];
        }

        // Settlement Details: how the bills were paid, per store (DashboardFigures::settlement). A split bill counts under
        // each of its payments, and the rows add up to the bills less the returns.
        $settlement = app(DashboardFigures::class)->settlement($storeIds->map(fn ($id) => (int) $id)->all(), $from, $to);
        $settlementColumns = $stores->map(fn ($st) => ['key' => 'store_'.$st->id, 'label' => ! empty($st->city) ? $st->city : $st->name])->values()->all();
        $byColumn = fn (array $values) => collect($values)->mapWithKeys(fn ($amount, $id) => ['store_'.$id => $amount])->all();
        $settlementRows = array_map(fn ($row) => [...$row, 'values' => $byColumn($row['values'])], $settlement['rows']);
        $settlementColumnTotals = $byColumn($settlement['storeTotals']);
        $grandSettlementTotal = $settlement['total'];

        // Hourly Sales Points (10 AM to 10 PM) - real per-hour aggregation for today, always
        // "today" regardless of the selected from/to range (matches this chart's own subtitle).
        // Previously this was 3 fixed fake buckets (15%/35%/50% of the day's total, always in the
        // same 3 slots) rather than a real query grouped by hour.
        // One bucket per real hour (0-23), covering the full day so a sale outside typical store
        // hours doesn't silently vanish from the chart instead of being bucketed.
        $hourlyBuckets = array_map(function ($h) {
            $displayHour = $h % 12 === 0 ? 12 : $h % 12;

            return ['label' => $displayHour.($h < 12 ? ' AM' : ' PM'), 'start' => $h, 'end' => $h + 1];
        }, range(0, 23));
        $hourExpr = BusinessDay::hourSql('sale_date');
        $todaySalesByHour = $scope(PosSale::query())
            ->whereBetween('sale_date', BusinessDay::range(BusinessDay::today()))
            ->selectRaw("{$hourExpr} as hr, COUNT(*) as bills, SUM(grand_total) as amt")
            ->groupBy('hr')
            ->get()
            ->keyBy('hr');

        $hourlyPoints = array_map(function ($bucket) use ($todaySalesByHour) {
            $bills = 0;
            $amount = 0.0;
            for ($h = $bucket['start']; $h < $bucket['end']; $h++) {
                $row = $todaySalesByHour->get($h);
                if ($row) {
                    $bills += (int) $row->bills;
                    $amount += (float) $row->amt;
                }
            }

            return ['label' => $bucket['label'], 'bills' => $bills, 'salesAmount' => round($amount, 2)];
        }, $hourlyBuckets);

        // Last 10 Days Business Trend (Daily) - the old "if today and zero, use the (now
        // date-range-scoped) running total" fallback no longer makes sense once $totalSales
        // reflects the selected range instead of all-time, so it's dropped. This used to run 2
        // individual queries per day (20 total for the 10-day window); replaced with one grouped
        // query across the whole window, same consolidation pattern as the per-store sections above.
        $trendRangeStart = now(BusinessDay::tz())->subDays(9)->startOfDay();
        $trendRangeEnd = now(BusinessDay::tz())->endOfDay();
        $dailyTrendByDate = $scope(PosSale::query())
            ->whereBetween('sale_date', BusinessDay::range($trendRangeStart, $trendRangeEnd))
            ->selectRaw(BusinessDay::dateSql('sale_date').' as d, COALESCE(SUM(grand_total), 0) as sales, COALESCE(SUM(total_qty), 0) as units')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $dailyTrendPoints = [];
        for ($i = 9; $i >= 0; $i--) {
            $day = now(BusinessDay::tz())->subDays($i);
            $date = $day->toDateString();
            $label = $day->format('d M');
            $agg = $dailyTrendByDate->get($date);

            $dailyTrendPoints[] = [
                'label' => $label,
                'salesAmount' => (float) ($agg->sales ?? 0),
                'units' => (float) ($agg->units ?? 0),
            ];
        }

        // Sales Person of the Day - joined through pos_sales so this respects the selected date
        // range and store scope instead of aggregating every sales-man's entire history globally.
        $salesPersonQuery = StoreQuery::table('pos_sale_items')
            ->leftJoin('employees', 'pos_sale_items.sales_man_id', '=', 'employees.id')
            ->join('pos_sales', 'pos_sale_items.pos_sale_id', '=', 'pos_sales.id')
            ->whereBetween('pos_sales.sale_date', BusinessDay::range($from, $to))
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('pos_sales.store_id', $storeId))
            ->select(
                DB::raw('COALESCE(pos_sale_items.sales_man_name, employees.name, "Store Admin") as name'),
                DB::raw('SUM(pos_sale_items.quantity) as saleQty'),
                DB::raw('SUM(pos_sale_items.subtotal) as value')
            )
            ->groupBy(DB::raw('COALESCE(pos_sale_items.sales_man_name, employees.name, "Store Admin")'))
            ->orderByDesc('saleQty')
            ->limit(10)
            ->get();

        $salesPersonRows = $salesPersonQuery->map(fn ($r) => [
            'name' => $r->name,
            'saleQty' => (float) $r->saleQty,
            'value' => (float) $r->value,
        ])->all();

        return response()->json([
            'success' => true,
            'data' => [
                // UI Contract Schema for React Dashboard.jsx
                'metrics' => [
                    'totalBills' => [
                        'amount' => $totalSales,
                        'count' => $totalOrders,
                        'unsettledCount' => (int) $salesAgg->unsettled_count,
                        // {direction, changePercent} - MetricCard's TrendBadge expects this shape,
                        // not a plain string; a literal "+12.5%" string rendered as "undefined%"
                        // in a red down-arrow badge regardless of the real number's sign.
                        'trend' => $computeTrend($totalSales, $prevTotalSales),
                    ],
                    'settlements' => [
                        'amount' => (float) $salesAgg->settled_amount,
                        'unsettledAmount' => (float) $salesAgg->unsettled_amount,
                        'unsettledCount' => (int) $salesAgg->unsettled_count,
                        'trend' => $computeTrend($salesAgg->settled_amount, $prevSalesAgg->settled_amount),
                    ],
                    'employees' => [
                        'present' => $presentEmployees,
                        'total' => $totalEmployees,
                        'trend' => $metricHistory['employees'],
                    ],
                    'stockValue' => [
                        'amount' => $totalStockValue,
                        'trend' => $metricHistory['stockValue'],
                    ],
                    'returns' => [
                        'amount' => $totalReturns,
                        'count' => $totalReturnCount,
                        'trend' => $computeTrend($totalReturns, $prevTotalReturns),
                    ],
                    'purchaseReturns' => [
                        'amount' => $totalPurchaseReturns,
                        'count' => $totalPurchaseReturnCount,
                        'trend' => $computeTrend($totalPurchaseReturns, $prevTotalPurchaseReturns),
                    ],
                    'purchases' => [
                        // Sum of Direct Purchase entries + Invoices (Transport Entry -> Invoice ->
                        // Inventory Entry flow) - two independent real sources, not just one.
                        'amount' => $totalPurchases,
                        'count' => $totalPurchaseCount,
                        'trend' => $computeTrend($totalPurchases, $prevTotalPurchases),
                    ],
                    'gst' => [
                        'amount' => $totalTaxCollected,
                        'trend' => $computeTrend($totalTaxCollected, $prevTotalTax),
                    ],
                    'profitLoss' => [
                        'amount' => $grossProfit,
                        'itemsMissingCost' => $itemsMissingCost,
                        'trend' => $computeTrend($grossProfit, $prevGrossProfit),
                    ],
                    'receivables' => [
                        // The same figure as Finance > Receivable: credit bills, dealer invoices and opening balances.
                        'amount' => app(DashboardFigures::class)->owed('receivable', $storeId && $storeId !== 'all' ? (int) $storeId : null),
                    ],
                ],
                'charts' => [
                    'hourlySales' => [
                        'title' => 'Sales Graph (Hourly)',
                        'subtitle' => "Today's sales performance by hour",
                        'points' => $hourlyPoints,
                    ],
                    'dailyTrend' => [
                        'title' => 'Business Trend (Daily)',
                        'subtitle' => 'Sales value and units over the last 10 days',
                        'points' => $dailyTrendPoints,
                    ],
                ],
                'tables' => [
                    'fastMovingSection' => [
                        'title' => 'Fast Moving Products',
                        'rows' => $topSellingRows,
                    ],
                    'supplierPayments' => [
                        'title' => 'Supplier Payments',
                        'rows' => $supplierPaymentRows,
                        'totalBalance' => $supplierPaymentsTotalBalance,
                        'overdueCount' => $supplierPaymentsOverdueCount,
                        'overdueDays' => $overdueThresholdDays,
                    ],
                    'salesPersonOfTheDay' => [
                        'title' => 'Sales Person of the Day',
                        'rows' => $salesPersonRows,
                    ],
                    'topSellingItems' => [
                        'title' => 'Fast Moving Products',
                        'rows' => $topSellingRows,
                    ],
                    'topCustomers' => [
                        'title' => 'Top Customers',
                        'rows' => $topCustomerRows,
                    ],
                    'dailySalesSummary' => [
                        'title' => 'Daily Sales Summary',
                        'rows' => $dailySummaryRows,
                        'totals' => [
                            'count' => $totalOrders,
                            'quantity' => $totalUnitsSold,
                            'value' => $totalSales,
                        ],
                    ],
                    'settlementDetails' => [
                        'title' => 'Settlement Details',
                        'columns' => $settlementColumns,
                        'rows' => $settlementRows,
                        'columnTotals' => $settlementColumnTotals,
                        'grandTotal' => $grandSettlementTotal > 0 ? $grandSettlementTotal : $totalSales,
                    ],
                ],
                // Legacy overview keys for backwards compatibility
                'overview' => [
                    'total_sales' => $totalSales,
                    'total_orders' => $totalOrders,
                    'total_products' => $totalProducts,
                    'total_customers' => $totalCustomers,
                    'total_stock_qty' => $totalStockQty,
                    'low_stock_alerts' => $lowStockAlerts,
                ],
                'recent_sales' => PosSale::with(['customer', 'user', 'settlement', 'appliedReturn'])->orderBy('id', 'desc')->limit(5)->get(),
                'top_products' => $topSellingRows,
                'monthly_trend' => $dailyTrendPoints,
            ],
        ]);
    }

    public function warehouse(Request $request)
    {
        $storeId = $request->header('X-Company-Scope-Id') ?? $request->input('company_id');
        $stock = StoreQuery::table('stocks')
            ->leftJoin('products', 'stocks.product_id', '=', 'products.id')
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('stocks.store_id', $storeId))
            ->selectRaw('COALESCE(SUM(stocks.quantity), 0) as quantity,
                COALESCE(SUM(CASE WHEN stocks.available_quantity <= COALESCE(products.min_stock, 10) THEN 1 ELSE 0 END), 0) as low_count,
                COALESCE(SUM(CASE WHEN stocks.quantity <= 0 THEN 1 ELSE 0 END), 0) as empty_count,
                COALESCE(SUM(stocks.quantity * COALESCE(products.cost_price, 0)), 0) as value')
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'total_items_in_stock' => (float) $stock->quantity,
                'low_stock_items' => (int) $stock->low_count,
                'out_of_stock_items' => (int) $stock->empty_count,
                'total_inventory_val' => (float) $stock->value,
                'recent_grns' => DirectPurchase::query()
                    ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('store_id', $storeId))
                    ->orderBy('id', 'desc')
                    ->limit(5)
                    ->get(['id', 'purchase_no', 'supplier_name', 'purchase_date', 'total_amount']),
                'recent_dispatches' => StockOutward::query()
                    ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('source_store_id', $storeId))
                    ->with('targetStore:id,name')
                    ->orderBy('id', 'desc')
                    ->limit(5)
                    ->get(['id', 'outward_no', 'target_store_id', 'outward_date', 'status']),
            ],
        ]);
    }

    public function summary(Request $request)
    {
        $today = now()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $sales = PosSale::query()->selectRaw(
            'COALESCE(SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN grand_total ELSE 0 END), 0) as today_total,
             COALESCE(SUM(CASE WHEN sale_date >= ? AND sale_date < ? THEN 1 ELSE 0 END), 0) as today_count,
             COALESCE(SUM(grand_total), 0) as total',
            [$today, $tomorrow, $today, $tomorrow]
        )->toBase()->first();
        $todaySales = (float) $sales->today_total;
        $todayOrders = (int) $sales->today_count;

        return response()->json([
            'success' => true,
            'data' => [
                'totalBillsToday' => $todayOrders,
                'totalSettlementToday' => $todaySales,
                'unsettledBills' => 0,
                'todaySales' => $todaySales,
                'todayOrders' => $todayOrders,
                'yesterdaySales' => 0,
                'thisMonthSales' => (float) $sales->total,
                'averageBillValue' => $todayOrders > 0 ? round($todaySales / $todayOrders, 2) : 0,
            ],
        ]);
    }

    public function attentionSummary(Request $request)
    {
        // Mobile never sets the X-Company-Scope-Id header (no store-switcher there, unlike
        // desktop's Navbar) - without falling back to the user's own store, $storeId stayed
        // null and $scope became a no-op, silently running every count unscoped across ALL
        // stores instead of the caller's, matching PosSaleController::store()'s fallback.
        $storeId = $request->header('X-Company-Scope-Id')
            ?? $request->input('company_id')
            ?? $request->user()?->store_id;
        $scope = fn ($q) => ($storeId && $storeId !== 'all') ? $q->where('store_id', $storeId) : $q;

        // 1. Low Stock Alerts: at or under the product's reorder level, as on the Warehouse tab
        $lowStock = Stock::query()->join('products', 'products.id', '=', 'stocks.product_id')
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('stocks.store_id', $storeId))
            ->whereRaw('stocks.available_quantity <= COALESCE(products.min_stock, 10)')->count();

        // 2. Pending Approvals
        $pendingApprovals = (int) ($scope(SalesApproval::query())->where('status', 'PENDING')->count());

        // 3. Overdue Payables: supplier bills past their due date, or older than 30 days when they have none
        $overduePayables = app(SupplierDues::class)
            ->open($storeId && $storeId !== 'all' ? (int) $storeId : null, dueBy: now()->toDateString(), datedBy: now()->subDays(SupplierDues::OVERDUE_DAYS)->toDateString())
            ->filter(fn ($bill) => SupplierDues::overdue($bill->due_date, $bill->bill_date))->count();

        // 4. Employees on Leave (today)
        $employeesOnLeave = (int) (Attendance::whereDate('date', now()->toDateString())
            ->where('status', 'LEAVE')
            ->whereHas('employee', fn ($q) => $scope($q))
            ->count());

        return response()->json([
            'success' => true,
            'data' => [
                'low_stock' => $lowStock,
                'pending_approvals' => $pendingApprovals,
                'overdue_payables' => $overduePayables,
                'employees_on_leave' => $employeesOnLeave,
            ],
        ]);
    }
}
