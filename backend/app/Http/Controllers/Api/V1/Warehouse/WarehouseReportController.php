<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Stock;
use App\Models\Store;
use App\Services\Reports\AnalysisFields;
use App\Services\Reports\ReportSummaryService;
use App\Services\Reports\WarehouseReports;
use App\Services\Tenancy\StoreContext;
use App\Services\Tenancy\StoreQuery;
use App\Support\GroupAggregationService;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;

class WarehouseReportController extends Controller
{
    public function __construct(
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    /** Summary layouts: the datasets this page can summarise, and one summary (grouped and totalled in the database). */
    public function summaryLayouts(ReportSummaryService $summaries)
    {
        return response()->json(['success' => true, 'data' => $summaries->layouts('warehouse')]);
    }

    public function summary(Request $request, string $dataset, ReportSummaryService $summaries)
    {
        $request->validate(['layout' => 'required|string|max:40', 'from' => 'nullable|date', 'to' => 'nullable|date']);

        return response()->json(['success' => true, 'data' => $summaries->run('warehouse', $dataset, $request->input('layout'),
            $request->input('from'), $request->input('to'), $request->attributes->get('store_context_ids', []))]);
    }

    /** Rows of the Warehouse Reports tabs built here: purchase orders, purchase tax, sections, transfers, retail cover. */
    public function report(Request $request, string $report, WarehouseReports $reports)
    {
        abort_unless(in_array($report, [...WarehouseReports::REPORTS, ...WarehouseReports::PAGE_REPORTS], true), 404);

        return response()->json(['success' => true, 'data' => $reports->rows($report, $request->attributes->get('store_context_ids', [])), ...WholeList::notice()]);
    }

    public function index(Request $request)
    {
        return $this->stockLedger($request);
    }

    /**
     * Enterprise pivot: stock qty/cost/retail value by any two of
     * store/brand/category, e.g. "retail value by brand x store". Point-in-time
     * snapshot (stock has no date dimension), so no date filter here -- unlike
     * salesPivot()/salesVsPurchase() which are all date-ranged. Thin wrapper
     * around GroupAggregationService::crossTab(), driven by
     * config('pagination.resources.stocks.pivotable_columns'/'measures').
     */
    public function stockPivot(Request $request)
    {
        $storeId = $request->input('company_id') ?: $request->header('X-Company-Scope-Id');
        $storeId = ($storeId && $storeId !== 'all') ? $storeId : null;

        $query = Stock::query();
        if ($storeId) {
            $query->where('stocks.store_id', $storeId);
        }

        $result = $this->groupAggregationService->crossTab($query, 'stocks', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function stockLedger(Request $request)
    {
        $storeId = $this->resolveStoreId($request, 1);

        $query = Stock::with(['product.category', 'product.brand', 'store'])
            ->where('store_id', $storeId);

        if ($request->boolean('all')) {
            [$stocks, $whole] = WholeList::read($query, $request, ['id' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $stocks,
                ...$whole,
            ]);
        }

        $result = $this->paginationService->paginate($query, 'stock_transactions', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'quantity', 'created_at'],
        ]);

        return response()->json($result);
    }

    public function lowStock(Request $request)
    {
        $storeId = $this->resolveStoreId($request, 1);

        $query = Stock::with(['product', 'store'])
            ->where('store_id', $storeId)
            ->whereHas('product', function ($q) {
                $q->whereColumn('stocks.quantity', '<=', 'products.min_stock');
            });

        // Previously always unbounded (no pagination at all, regardless of
        // request params) - capped even on an explicit ?all=true, same
        // reasoning as the master-list endpoints' all=true caps.
        if ($request->boolean('all')) {
            [$lowStocks, $whole] = WholeList::read($query, $request, ['id' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $lowStocks,
                ...$whole,
            ]);
        }

        // This used Laravel's plain paginate() directly, bypassing PaginationService like
        // every sibling method in this controller -- meaning no cursor mode, no sort
        // whitelist, and a bespoke response shape instead of the app's standard one.
        $result = $this->paginationService->paginate($query, 'stock_transactions', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'quantity', 'created_at'],
        ]);

        return response()->json($result);
    }

    public function valuation(Request $request)
    {
        $storeId = $this->resolveStoreId($request, 1);

        $summary = StoreQuery::table('stocks')
            ->join('products', 'stocks.product_id', '=', 'products.id')
            ->where('stocks.store_id', $storeId)
            ->selectRaw('SUM(stocks.quantity) as total_units, SUM(stocks.quantity * products.cost_price) as total_cost_value, SUM(stocks.quantity * products.selling_price) as total_retail_value')
            ->first();

        return response()->json([
            'success' => true,
            'data' => $summary,
        ]);
    }

    /** Stock on hand by any field of AnalysisFields: from the item, or from the purchase the pieces came in with. */
    public function stockAnalyzer(Request $request)
    {
        $field = (string) $request->input('groupBy', 'brand');
        if (! in_array($field, AnalysisFields::of('stock'), true)) {
            return response()->json(['success' => true, 'data' => [], 'totals' => null, 'notice' => AnalysisFields::notice($field)]);
        }

        $storeId = $request->input('company_id') ?: $request->header('X-Company-Scope-Id');
        $storeId = ($storeId && $storeId !== 'all') ? (int) $storeId : null;

        $each = ['retail_value' => 'p.selling_price', 'qty' => '1', 'cost_value' => 'p.cost_price'];
        $rows = in_array($field, AnalysisFields::of('items'), true)
            ? AnalysisFields::group(StoreQuery::table('stocks as s')->when($storeId, fn ($q) => $q->where('s.store_id', $storeId)), $field, 's', 's',
                array_map(fn ($value) => "SUM(s.quantity * $value)", $each))
            : AnalysisFields::stockByOrigin($field, $storeId, $each);

        $data = AnalysisFields::sort($rows->map(function ($row) use ($field) {
            $qty = (float) $row->qty;
            $costValue = (float) $row->cost_value;
            $retailValue = (float) $row->retail_value;
            // margin % of retail, markup % of cost -- standard retail definitions.
            // markdown is the mirror case (selling below cost), 0 otherwise.
            $marginPerc = $retailValue > 0 ? round((($retailValue - $costValue) / $retailValue) * 100, 2) : 0;
            $markupPerc = $costValue > 0 ? round((($retailValue - $costValue) / $costValue) * 100, 2) : 0;
            $markdownPerc = ($costValue > 0 && $retailValue < $costValue)
                ? round((($costValue - $retailValue) / $costValue) * 100, 2)
                : 0;

            return [
                'description' => AnalysisFields::describe($field, $row),
                'sort' => $row->group_value,
                'qty' => $qty,
                'cost_price' => round($costValue, 2),
                'sale_price' => round($retailValue, 2),
                'margin_perc' => $marginPerc,
                'markup_perc' => $markupPerc,
                'markdown_perc' => $markdownPerc,
            ];
        }), $field, 'sale_price');

        $totalCost = round($data->sum('cost_price'), 2);
        $totalRetail = round($data->sum('sale_price'), 2);

        $totals = [
            'qty' => $data->sum('qty'),
            'cost_price' => $totalCost,
            'sale_price' => $totalRetail,
            'margin_perc' => $totalRetail > 0 ? round((($totalRetail - $totalCost) / $totalRetail) * 100, 2) : 0,
            'markup_perc' => $totalCost > 0 ? round((($totalRetail - $totalCost) / $totalCost) * 100, 2) : 0,
            'markdown_perc' => ($totalCost > 0 && $totalRetail < $totalCost) ? round((($totalCost - $totalRetail) / $totalCost) * 100, 2) : 0,
        ];

        return response()->json(['success' => true, 'data' => $data, 'totals' => $totals, ...WholeList::notice()]);
    }

    public function warehouseCustomization(Request $request)
    {
        $storeId = $this->resolveStoreId($request, null);
        $authorizedStores = app(StoreContext::class)->available($request->user());

        if ($request->isMethod('post') || $request->isMethod('put')) {
            if (! $storeId) {
                return response()->json(['success' => false, 'message' => 'companyId is required'], 422);
            }

            $store = $authorizedStores->find($storeId);
            if (! $store) {
                return response()->json(['success' => false, 'message' => 'Store not found'], 404);
            }

            $customization = $request->except(['companyId', 'company_id']);
            $store->update([
                'barcode_customization' => $customization,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Warehouse barcode customisation saved successfully',
                'data' => $store->barcode_customization,
            ]);
        }

        if ($storeId) {
            $store = $authorizedStores->find($storeId);
            if (! $store) {
                return response()->json(['success' => false, 'message' => 'Store not found'], 404);
            }
        } else {
            $store = null;
        }

        return response()->json([
            'success' => true,
            'data' => $store->barcode_customization ?? [],
        ]);
    }
}
