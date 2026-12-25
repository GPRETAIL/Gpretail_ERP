<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\PosReturnCreditUnavailableException;
use App\Exceptions\PosReturnNotReturnableException;
use App\Http\Controllers\Controller;
use App\Models\Barcode;
use App\Models\CreditLedger;
use App\Models\Customer;
use App\Models\CustomerPrice;
use App\Models\GiftCredit;
use App\Models\LoyaltyTransaction;
use App\Models\Notification;
use App\Models\PosPayment;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stock;
use App\Models\Store;
use App\Models\SystemConfiguration;
use App\Services\Approvals\ApprovalService;
use App\Services\Crm\LoyaltyLedger;
use App\Services\Crm\LoyaltyRedemption;
use App\Services\Dashboards\DashboardBroadcastService;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockRules;
use App\Services\Inventory\StockService;
use App\Services\Pos\PosCheckoutAttempt;
use App\Services\Pos\PosCheckoutWriter;
use App\Services\Pos\PosCounter;
use App\Services\Pos\PosCustomer;
use App\Services\Pos\PosOfflineBilling;
use App\Services\Pos\PosReturnWriter;
use App\Services\Reports\ReportBills;
use App\Services\Sales\BusinessDate;
use App\Services\Sales\CashRegisterService;
use App\Services\Sales\GiftCreditService;
use App\Services\Sales\Salespeople;
use App\Services\Settings\ChangeLog;
use App\Services\Tenancy\PagePermissions;
use App\Support\BusinessDay;
use App\Support\ConfigurationNames;
use App\Support\CostFields;
use App\Support\GroupAggregationService;
use App\Support\Gst\GstStates;
use App\Support\PaginationService;
use App\Support\Sales\LineTax;
use App\Support\WholeList;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PosSaleController extends Controller
{
    /** What a printed receipt needs beside the bill: each line's product and the label that was scanned, and the goods given back on it. */
    private const RECEIPT = ['customer', 'items.product', 'items.barcode:id,barcode', 'payments', 'appliedReturn.items.product', 'appliedReturn.items.barcode:id,barcode'];

    public function __construct(
        private readonly StockService $stockService,
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    /** Every reply of these pages: without cost and margin when the role may not see them. */
    public function callAction(string $method, array $parameters): mixed
    {
        return CostFields::hide($this->{$method}(...array_values($parameters)), request()->user());
    }

    public function nextBillNo(Request $request)
    {
        $storeId = (int) ($request->header('X-Company-Scope-Id') ?: $request->input('store_id', 1));
        $counterId = PosCounter::find($request->user()?->counter_id, (int) $storeId)?->id;
        $business = app(BusinessDate::class)->forCounter((int) $storeId, $counterId);
        $billNo = DocumentNumberService::peek($storeId, 'INV', $business['shifted'] ? Carbon::parse($business['date']) : null);

        return response()->json([
            'success' => true,
            'data' => [
                'billNo' => preg_match('/^INV-.+-(\d{8})-(C?\d+|F\d+-\d+)$/', $billNo, $parts) ? substr($parts[1], 2).'-'.$parts[2] : $billNo,
                'bill_no' => $billNo,
                'invoice_no' => $billNo,
                'date' => now()->toIso8601String(),
            ],
        ]);
    }

    public function latestDocument(Request $request)
    {
        $sale = PosSale::select(['id', 'store_id', 'invoice_no', 'grand_total', 'created_at'])->latest('id')->first();
        $return = app(PagePermissions::class)->allows($request->user(), '/sales/pos-sales-return', 'view')
            ? PosReturn::select(['id', 'store_id', 'return_no', 'total_refund', 'created_at'])->latest('id')->first() : null;
        $document = null;
        if ($sale) {
            $document = ['id' => $sale->id, 'type' => 'sale', 'store_id' => $sale->store_id, 'bill_no' => $sale->bill_no,
                'grand_total' => (float) $sale->grand_total, 'documentAt' => $sale->created_at?->toIso8601String()];
        }
        if ($return && (! $sale || $return->created_at->greaterThanOrEqualTo($sale->created_at))) {
            $document = ['id' => $return->id, 'type' => 'return', 'store_id' => $return->store_id, 'return_no' => $return->return_no,
                'total_refund' => (float) $return->total_refund, 'documentAt' => $return->created_at?->toIso8601String()];
        }

        return response()->json(['success' => true, 'data' => $document]);
    }

    public function barcodes(Request $request)
    {
        $barcode = $request->input('barcode') ?? $request->input('q') ?? $request->input('search');
        if (! $barcode) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $storeId = $this->resolveStoreId($request, 1);

        // Per-unit/per-variant barcode first - this is what Direct Purchase
        // + Barcode Generation actually produce (PIECE: one row per unit,
        // PACK/CUT: one shared row per variant). Falls back to the older
        // single barcode-per-product match below for anything that never
        // went through that flow (e.g. bulk-imported products).
        $barcodeRow = Barcode::where('barcode', $barcode)
            ->where('is_active', true)
            ->with(['product.category', 'product.brand', 'product.tax', 'variant'])
            ->first();

        if ($barcodeRow && $barcodeRow->product) {
            $product = $barcodeRow->product;
            $sellingMode = strtoupper((string) ($product->selling_mode ?: 'PIECE'));
            $variantId = $barcodeRow->variant_id;

            $stockQty = $variantId
                ? (float) (Stock::where('store_id', $storeId)->where('variant_id', $variantId)->value('quantity') ?? 0)
                : (float) (Stock::where('store_id', $storeId)->where('product_id', $product->id)->whereNull('variant_id')->value('quantity') ?? 0);

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'code' => $product->code,
                    'barcode' => $barcodeRow->barcode,
                    'barcodeId' => $barcodeRow->id,
                    'variantId' => $variantId,
                    'sellingMode' => $sellingMode,
                    'requiresQuantityPrompt' => in_array($sellingMode, ['PACK', 'CUT'], true),
                    'sku' => $product->sku,
                    'selling_price' => (float) $barcodeRow->selling_price,
                    'mrp' => (float) $barcodeRow->mrp,
                    'discount_perc' => (float) $barcodeRow->discount_perc,
                    'final_price' => (float) $barcodeRow->final_price,
                    'tax_rate' => $product->tax ? $product->tax->rateForPrice((float) ($barcodeRow->final_price ?: $barcodeRow->selling_price)) : 0.00,
                    'tax_inclusive' => (bool) $product->tax?->sales_price_includes_tax,
                    'stock_qty' => $stockQty,
                    'product' => $product,
                ],
            ]);
        }

        // The size/variant's own code (VAR-...), which the item list shows.
        $variant = ProductVariant::findByCode((string) $barcode);
        $product = $variant?->product ?? Product::with(['category', 'brand', 'tax', 'stocks'])
            ->where('barcode', $barcode)
            ->orWhere('code', $barcode)
            ->orWhere('sku', $barcode)
            ->first();

        if (! $product) {
            return response()->json(['success' => false, 'message' => 'Barcode not found', 'data' => null], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'barcode' => $variant->barcode ?? $product->barcode,
                'barcodeId' => null,
                'variantId' => $variant?->id,
                'sellingMode' => $sellingMode = strtoupper((string) ($product->selling_mode ?: 'PIECE')),
                'requiresQuantityPrompt' => $variant && in_array($sellingMode, ['PACK', 'CUT'], true),
                'sku' => $product->sku,
                'selling_price' => (float) $product->selling_price,
                'mrp' => (float) $product->mrp,
                'tax_rate' => $product->tax ? $product->tax->rateForPrice((float) $product->selling_price) : 0.00,
                'tax_inclusive' => (bool) $product->tax?->sales_price_includes_tax,
                'stock_qty' => $product->is_service ? Product::SERVICE_STOCK : (float) ($variant
                    ? Stock::where('store_id', $storeId)->where('variant_id', $variant->id)->value('quantity')
                    : $product->stocks->sum('quantity')),
                'isService' => (bool) $product->is_service,
                'product' => $product,
            ],
        ]);
    }

    public function stockProducts(Request $request)
    {
        $search = $request->input('search') ?? $request->input('q') ?? '';
        $storeId = $this->resolveStoreId($request, 1);

        $allowWithoutStock = StockRules::allowsSaleWithoutStock((int) $storeId);
        $brandId = (int) $request->input('brand_id');
        // Active products matching the search (name, code or barcode); used for stock rows and, below, for items with no stock row yet.
        $matchSearch = function ($q) use ($search, $brandId) {
            $q->where('is_active', true)->when($brandId > 0, fn ($match) => $match->where('brand_id', $brandId));
            if ($search) {
                $q->where(fn ($match) => $match->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")->orWhere('barcode', 'like', "%{$search}%"));
            }
        };
        $query = Stock::with(['product.brand', 'product.category', 'product.tax', 'variant:id,barcode'])
            ->where('store_id', $storeId)->whereHas('product', fn ($q) => $q->where('is_service', false))
            ->when(! $allowWithoutStock, fn ($q) => $q->where('quantity', '>', 0))
            ->whereHas('product', $matchSearch);

        // POSSales.jsx does live search-as-you-type (small, frequent
        // requests - the 50 cap keeps those fast); LegacyPos.jsx instead
        // pre-loads the catalog (all=true) for client-side filtering, and in
        // a shop with more than that searches the rest with ?limit=200.
        $limit = $request->boolean('all') ? 2000 : min(200, max(1, (int) $request->input('limit', 50)));
        $stocks = $query->orderBy('id')->limit($limit)->get();

        if ($allowWithoutStock && $stocks->count() < $limit) {
            // Catalog reads must not create stock rows. Checkout opens them transactionally.
            $matchProduct = function ($q) use ($matchSearch, $storeId) {
                $q->where('company_id', $storeId);
                $matchSearch($q);
            };
            $variants = ProductVariant::with(['product.brand', 'product.category', 'product.tax'])
                ->whereHas('product', $matchProduct)
                ->whereDoesntHave('stock', fn ($q) => $q->where('store_id', $storeId))
                ->orderBy('id')->limit($limit - $stocks->count())->get();
            foreach ($variants as $variant) {
                $stocks->push((new Stock(['product_id' => $variant->product_id, 'variant_id' => $variant->id, 'quantity' => 0]))
                    ->setRelation('product', $variant->product)->setRelation('variant', $variant));
            }
            if ($stocks->count() < $limit) {
                $products = Product::with(['brand', 'category', 'tax'])->where($matchProduct)->where('is_service', false)
                    ->whereDoesntHave('variants')->whereDoesntHave('stocks', fn ($q) => $q->where('store_id', $storeId))
                    ->orderBy('id')->limit($limit - $stocks->count())->get();
                foreach ($products as $product) {
                    $stocks->push((new Stock(['product_id' => $product->id, 'quantity' => 0]))
                        ->setRelation('product', $product)->setRelation('variant', null));
                }
            }
        }

        // The old counter screen says so when there are more products than it lists.
        $capped = ($request->boolean('all') || $request->has('limit')) && $stocks->count() >= $limit;
        // Services (stitching, alteration) are always sellable: shown with SERVICE_STOCK, never take stock out.
        $services = Product::with(['brand', 'category', 'tax'])->where('company_id', $storeId)->where('is_service', true)->where($matchSearch)
            ->orderBy('name')->limit($limit)->get();
        foreach ($services as $service) {
            $stocks->push((new Stock(['product_id' => $service->id, 'quantity' => Product::SERVICE_STOCK]))
                ->setRelation('product', $service)->setRelation('variant', null));
        }

        $data = $stocks->map(function ($s) {
            $sellingMode = strtoupper((string) ($s->product?->selling_mode ?: 'PIECE'));

            return [
                'id' => $s->product_id,
                'productId' => $s->product_id,
                'variantId' => $s->variant_id,
                'sellingMode' => $sellingMode,
                'requiresQuantityPrompt' => in_array($sellingMode, ['PACK', 'CUT'], true),
                // The scannable code lives on the variant (and its printed labels); products often have none.
                'barcode' => $s->variant?->barcode ?: $s->product?->barcode,
                'code' => $s->product?->code,
                'productName' => $s->product?->name,
                'qty' => (float) $s->quantity,
                'mrp' => (float) ($s->product->mrp ?? 0),
                'price' => (float) ($s->product->selling_price ?? 0),
                'cost' => (float) ($s->product->cost_price ?? 0),
                'tax' => (float) ($s->product?->tax?->rateForPrice((float) ($s->product->selling_price ?? 0)) ?? 0),
                'taxInclusive' => (bool) $s->product?->tax?->sales_price_includes_tax,
                'taxName' => $s->product?->tax?->name,
                'taxType' => $s->product?->tax?->type,
                'brandId' => $s->product?->brand_id,
                'brandName' => $s->product?->brand?->name,
                'hsnCode' => $s->product?->hsn_code,
                'isService' => (bool) $s->product?->is_service,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            ...($capped ? ['capped' => true] : []),
        ]);
    }

    public function posReturns(Request $request)
    {
        return response()->json([
            'success' => true,
            'data' => [],
            'pagination' => ['total' => 0, 'current_page' => 1, 'last_page' => 1, 'per_page' => 50],
        ]);
    }

    public function touchSales(Request $request)
    {
        $products = Product::where('is_active', true)->with(['category', 'tax'])->limit(30)->get();

        return response()->json([
            'success' => true,
            'data' => $products,
        ]);
    }

    public function posOldSales(Request $request)
    {
        $query = $this->filteredSalesQuery($request);

        if ($request->boolean('all') || in_array($request->input('limit'), ['500', '1000', 500, 1000], true)) {
            [$sales, $whole] = WholeList::read($query, $request, ['id' => 'desc']);

            return response()->json(['success' => true, 'data' => $sales, ...$whole]);
        }

        // See index()'s comment above: sorting is left to PaginationService so ?sort= values
        // other than id actually work, instead of being silently shadowed by a query-level
        // orderBy() applied before the service ever sees the query.
        $paginated = $this->paginationService->paginate($query, 'pos_old_sales', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'sale_date', 'invoice_no', 'created_at'],
        ]);

        return response()->json($paginated);
    }

    private function filteredSalesQuery(Request $request)
    {
        $storeId = $request->header('X-Company-Scope-Id');

        return PosSale::with(['appliedReturn', 'settlement', 'customer', 'user:id,name', 'items.product', 'items.barcode', 'payments'])
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('store_id', $storeId))
            // The mobile Sales screen's search box has always sent this param, but nothing here
            // ever read it - every keystroke silently no-opped and kept showing the same
            // unfiltered recent-sales list regardless of what was typed.
            ->when($request->filled('from') && $request->filled('to'), function ($q) use ($request) {
                $q->whereBetween('sale_date', BusinessDay::range($request->input('from'), $request->input('to')));
            })
            ->when($request->filled('billNo'), fn ($query) => $query->billNumber((string) $request->input('billNo')))
            // POS Sales and POS Old, "search in": Customer, Products or Barcode.
            ->when($request->filled('customerName'), fn ($q) => $q->whereHas('customer', fn ($c) => $c->where(fn ($match) => $match
                ->where('name', 'like', '%'.trim($request->input('customerName')).'%')->orWhere('phone', 'like', '%'.trim($request->input('customerName')).'%'))))
            ->when($request->filled('product'), fn ($q) => $q->whereHas('items.product', fn ($p) => $p->where(fn ($match) => $match
                ->where('name', 'like', '%'.trim($request->input('product')).'%')->orWhere('code', 'like', '%'.trim($request->input('product')).'%'))))
            ->when($request->filled('barcode'), function ($q) use ($request) {
                $code = '%'.trim($request->input('barcode')).'%';
                $q->whereHas('items', fn ($line) => $line->where(fn ($match) => $match->whereHas('barcode', fn ($label) => $label->where('barcode', 'like', $code))
                    ->orWhereHas('variant', fn ($variant) => $variant->where('barcode', 'like', $code))
                    ->orWhereHas('product', fn ($product) => $product->where('barcode', 'like', $code))));
            })
            // The customer's own page (mobile): only this customer's bills.
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', (int) $request->input('customer_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = trim($request->input('search'));
                $q->where(function ($sub) use ($s) {
                    $sub->where(fn ($number) => $number->billNumber($s)->orWhere('invoice_no', 'like', "%{$s}%"))
                        ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%"));
                });
            });
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredSalesQuery($request), 'pos_sales', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function oldSalesGroupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredSalesQuery($request), 'pos_old_sales', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredSalesQuery($request);

        // SalesReports.jsx's getAllRows() helper always asks for all=true so
        // it can aggregate every sale client-side - unlike every sibling
        // list endpoint in this app, this one never honored that, so every
        // report on that page was silently capped at the 50 most recent
        // sales regardless of the report's actual date range.
        if ($request->boolean('all') || in_array($request->input('limit'), ['500', '1000', 500, 1000], true)) {
            [$sales, $whole] = $request->input('view') === 'report' ? ReportBills::read($query, $request) : WholeList::read($query, $request, ['id' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $sales,
                ...$whole,
            ]);
        }

        // Sorting is left to PaginationService::applySorting() below (allowed_sorts +
        // tie-breaker) -- a query-level ->orderBy('id','desc') here used to run
        // unconditionally and get applied to $query before the service ever saw it, which
        // makes applySorting() skip re-sorting entirely (it only sorts when the query
        // arrives with no existing orders). That silently broke every ?sort= value except
        // id -- the endpoint always returned newest-first regardless of what was requested.
        $paginated = $this->paginationService->paginate($query, 'pos_sales', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'sale_date', 'invoice_no', 'grand_total', 'created_at'],
        ]);

        return response()->json($paginated);
    }

    public function show(int|string $id)
    {
        $sale = PosSale::with(['settlement', 'customer', 'user:id,name', ...self::RECEIPT])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->withBillNo($sale),
        ]);
    }

    /**
     * POST /pos-old-sales - POSOld.jsx's payload shape predates and
     * differs from store()'s (barcodeId instead of productId,
     * discountAmt instead of discount, paidCash instead of cashAmount,
     * no card/UPI split) - this translates it and delegates to the same
     * store() logic rather than duplicating the sale-creation/stock/
     * batch/loyalty flow a second time.
     *
     * Exchange (isExchange: true, with returnItems): the returned items become a POS return against the
     * original bill (stock back, credit note) and its credit pays towards the new sale - both in one
     * transaction, so a failed sale leaves no orphan return.
     */
    /** What the billing screens need to know about stock: Warehouse Customisation's "sell without stock" switch. */
    public function stockRules(Request $request)
    {
        return response()->json(['success' => true, 'data' => [
            'allowSaleWithoutStock' => StockRules::allowsSaleWithoutStock((int) $this->resolveStoreId($request, 1)),
        ]]);
    }

    public function storeLegacy(Request $request)
    {
        if ($request->boolean('isExchange')) {
            return $this->storeExchange($request);
        }

        $items = collect($request->input('items', []))->map(fn ($item) => [
            'productId' => $item['barcodeId'] ?? null,
            'variantId' => $item['variantId'] ?? null,
            'qty' => $item['qty'] ?? null,
            'price' => $item['price'] ?? null,
            'mrp' => $item['mrp'] ?? null,
            'discount' => $item['discountAmt'] ?? 0,
            'tax' => $item['tax'] ?? null, // Missing: store() uses the product's own rate.
            'taxName' => $item['taxName'] ?? null,
            'taxType' => $item['taxType'] ?? null,
            'taxInclusive' => $item['taxInclusive'] ?? null,
        ])->all();

        // Set here on the server: what a page sends cannot say it.
        $request->attributes->set('prices_include_tax', true);
        $request->merge([
            'items' => $items,
            'customerId' => $request->input('customerId'),
            'customer' => $request->input('customer'),
            'cashAmount' => $request->input('paidCash', 0),
        ]);

        return $this->store($request);
    }

    private function storeExchange(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'returnItems' => 'required|array|list|min:1|max:500',
            'returnItems.*.productId' => 'required|integer',
            'returnItems.*.variantId' => 'nullable|integer|min:1',
            'returnItems.*.qty' => 'required|numeric|min:0.01',
            'returnItems.*.price' => 'nullable|numeric|min:0',
            'returnSaleId' => 'nullable|integer',
        ], ['returnItems.required' => 'Select the items being returned for this exchange.']);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors(), 'message' => $validator->errors()->first()], 422);
        }
        $storeId = (int) ($request->header('X-Company-Scope-Id') ?: ($request->user()->store_id ?? 1));
        // A return note or a scanned item has no bill to check against: a standalone return (needs approval).
        $sourceSaleId = $request->input('returnSaleType', 'pos_sale') === 'pos_sale' ? $request->input('returnSaleId') : null;

        try {
            return DB::transaction(function () use ($request, $storeId, $sourceSaleId) {
                $return = app(PosReturnWriter::class)->write($request, $storeId, [
                    'sourcePosSaleId' => $sourceSaleId ? (int) $sourceSaleId : null,
                    'items' => $request->input('returnItems'),
                    'customerId' => $request->input('customerId'),
                    'refundMode' => 'EXCHANGE',
                    'returnReasonId' => $request->input('returnReasonId'),
                    'returnReasonName' => $request->input('returnReasonName'),
                    'approvalToken' => $request->input('approvalToken'),
                ]);
                $request->merge(['appliedPosReturnId' => $return->id, 'isExchange' => false]);
                $response = $this->storeLegacy($request);
                if ($response->getStatusCode() >= 300) {
                    throw new HttpResponseException($response); // Undo the return with the failed sale.
                }

                return $response;
            });
        } catch (PosReturnNotReturnableException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        }
    }

    public function store(Request $request)
    {
        $startedAt = hrtime(true);
        $validator = Validator::make($request->all(), [
            'items' => 'required|array|list|min:1|max:1000',
            'items.*.productId' => 'required|integer',
            'items.*.barcodeId' => 'nullable|integer',
            'items.*.variantId' => 'nullable|integer|min:1',
            'items.*.qty' => 'required|numeric|min:0.01',
            'items.*.price' => 'required|numeric|min:0',
            'items.*.isGift' => 'nullable|boolean',
            'customerId' => 'nullable|exists:customers,id',
            'customer.name' => 'nullable|string|max:255',
            'customer.mobileNo' => 'nullable|string|max:50',
            'remarks' => 'nullable|string|max:500',
            'cashAmount' => 'nullable|numeric|min:0',
            'cardAmount' => 'nullable|numeric|min:0',
            'upiAmount' => 'nullable|numeric|min:0',
            'saleSaveAs' => 'nullable|in:paid_settled,unsettled',
            'checkoutKey' => 'nullable|uuid',
            'approvalToken' => 'nullable|string|max:100',
            'creditApprovalToken' => 'nullable|string|max:100',
            'loyaltyRedeem' => 'nullable|array',
            'loyaltyRedeem.points' => 'nullable|integer|min:0',
            'loyaltyRedeem.otpToken' => 'nullable|string|max:100',
            'loyaltyRedeem.approvalToken' => 'nullable|string|max:100',
            'vouchers' => 'nullable|array|list|max:'.GiftCreditService::MAX_PER_BILL,
            'vouchers.*.number' => 'required|string|max:80',
            'vouchers.*.amount' => 'nullable|numeric|min:0',
            'offline' => 'nullable|array',
            'offline.invoiceNo' => 'required_with:offline|string|max:80',
            'offline.billedAt' => 'required_with:offline|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        try {
            $response = DB::transaction(function () use ($request) {
                $user = $request->user();
                $storeId = $request->header('X-Company-Scope-Id') ?: ($user->store_id ?? $request->input('store_id', 1));
                $attempt = PosCheckoutAttempt::reserve($request, (int) $storeId);
                if ($attempt?->pos_sale_id) {
                    $existing = PosSale::where('store_id', $storeId)->findOrFail($attempt->pos_sale_id);

                    return response()->json(['success' => true, 'message' => 'Sale already saved', 'data' => $this->withBillNo($existing->load(self::RECEIPT))], 201)->header('X-Pos-Checkout-Replayed', '1');
                }
                $counter = PosCounter::find($user?->counter_id, (int) $storeId);
                if ($user?->counter_id && ! $counter) {
                    throw ValidationException::withMessages(['counter' => 'Select an active counter in this store before saving.']);
                }
                // A bill the till saved while it had no internet (see PosOfflineBilling).
                $offline = PosOfflineBilling::prepare($request, (int) $storeId, $counter);
                // A bill needs the cashier's counter, and (Sales Customisation) that counter's cash opened first.
                // Offline bills and sync replays were billed already; they are not refused now.
                if (! $offline && ! $request->attributes->get('authenticated_sync_replay')) {
                    $block = app(CashRegisterService::class)->billingBlock((int) $storeId, $counter?->id, $counter?->value ?? $counter?->config_value);
                    if ($block) {
                        throw new HttpResponseException(response()->json(['success' => false, ...$block], 422));
                    }
                }

                // An existing customer, or the name and mobile number typed at the till.
                $customerPayload = $request->input('customer');
                $customerId = $request->input('customerId')
                    ?: (is_array($customerPayload) ? PosCustomer::fromTyped($customerPayload['name'] ?? null, $customerPayload['mobileNo'] ?? null) : null);

                // Applied-return-credit: re-fetch and lock server-side -
                // never trust the client's refundAmount/receivedAmount math
                // for this, same principle as Settlement's reconciliation.
                $appliedReturn = null;
                $creditAmount = 0;
                $appliedPosReturnId = $request->input('appliedPosReturnId');
                if ($appliedPosReturnId) {
                    $appliedReturn = PosReturn::where('id', $appliedPosReturnId)
                        ->where('store_id', $storeId)
                        ->lockForUpdate()
                        ->first();

                    if (! $appliedReturn || $appliedReturn->credit_applied_to_sale_id) {
                        throw new PosReturnCreditUnavailableException;
                    }
                    // A return issued as a credit note is used by its own number (it has a balance and an expiry), not by the return.
                    if (GiftCredit::where('store_id', $storeId)->where('source_pos_return_id', $appliedReturn->id)->exists()) {
                        throw ValidationException::withMessages(['appliedPosReturnId' => 'This return was issued as a credit note. Use the credit note number instead.']);
                    }
                    if ((float) $appliedReturn->due_adjusted > 0) {
                        throw ValidationException::withMessages(['appliedPosReturnId' => PosReturnController::DUE_ADJUSTED_MESSAGE]);
                    }
                    $creditAmount = (float) $appliedReturn->total_refund;
                }

                $itemsData = $request->input('items');

                // Resolve the basket together. Per-line exists/product/barcode
                // lookups used hundreds of round trips on a large checkout.
                // These queries retain the normal tenant/store model scopes.
                $products = Product::whereKey(array_unique(array_column($itemsData, 'productId')))->get()->keyBy('id');
                $barcodeIds = array_values(array_filter(array_column($itemsData, 'barcodeId')));
                $barcodes = $barcodeIds ? Barcode::whereKey(array_unique($barcodeIds))->orderBy('id')->lockForUpdate()->get()->keyBy('id') : collect();
                $pieceBarcodes = [];
                foreach ($itemsData as $index => $item) {
                    $product = $products->get($item['productId']);
                    if (! $product) {
                        throw ValidationException::withMessages(["items.$index.productId" => 'Select a product available in this store.']);
                    }
                    if (! empty($item['barcodeId'])) {
                        $barcode = $barcodes->get($item['barcodeId']);
                        if (! $barcode || (int) $barcode->product_id !== (int) $product->id || (int) $barcode->variant_id !== (int) ($item['variantId'] ?? 0)) {
                            throw ValidationException::withMessages(["items.$index.barcodeId" => 'This barcode does not match the selected product and variant.']);
                        }
                        if (strtoupper((string) ($product->selling_mode ?: 'PIECE')) === 'PIECE') {
                            if ($offline && ! $barcode->is_active && ! isset($pieceBarcodes[$barcode->id]) && (float) $item['qty'] === 1.0) {
                                // Sold elsewhere while this till was offline; both customers have the goods.
                                $offline['issues'][] = ['type' => 'piece_resold', 'line' => $index, 'product' => $product->name, 'barcode' => $barcode->barcode,
                                    'message' => "Piece {$barcode->barcode} was already sold on another bill. Check which piece the customer took."];
                            } elseif ((float) $item['qty'] !== 1.0) {
                                throw ValidationException::withMessages(["items.$index.barcodeId" => 'One label is one piece. Set the quantity to 1.']);
                            } elseif (! $barcode->is_active || isset($pieceBarcodes[$barcode->id])) {
                                throw ValidationException::withMessages(["items.$index.barcodeId" => 'This piece barcode is already sold or appears more than once.']);
                            }
                            $pieceBarcodes[$barcode->id] = true;
                        }
                    }
                }

                // A line sent without a GST rate is charged the product's own sales tax. A rate that is sent stays, also 0.
                // An offline bill is printed and paid already, so it is not changed.
                if (! $offline && array_filter($itemsData, fn ($item) => ! isset($item['tax']))) {
                    $products->loadMissing(['salesTax', 'tax']);
                    $itemsData = array_map(function ($item) use ($products) {
                        $tax = $products->get($item['productId'])->salesTax ?? $products->get($item['productId'])->tax;

                        return isset($item['tax']) || ! $tax ? $item : [...$item, 'tax' => $tax->rateForPrice((float) $item['price']),
                            'taxInclusive' => $item['taxInclusive'] ?? (bool) $tax->sales_price_includes_tax,
                            'taxName' => $item['taxName'] ?? $tax->name, 'taxType' => $item['taxType'] ?? $tax->type];
                    }, $itemsData);
                }

                // A gift item is given free: it has no price or discount, only the stock it takes. Its normal price is kept as the
                // MRP, so the Gift Issue report can show what it was worth. Giving things away above the cashier's discount limit
                // needs the same approval as any other discount (the line looks like a 100% discount).
                foreach ($itemsData as $index => $item) {
                    if (! empty($item['isGift']) && ((float) $item['price'] > 0.004 || (float) ($item['discount'] ?? 0) > 0.004)) {
                        throw ValidationException::withMessages(["items.$index.isGift" => 'A gift item is given free. Remove its price and discount, or untick Gift.']);
                    }
                }

                $taxInclusive = $request->attributes->get('prices_include_tax') === true;
                // Discounts or lowered prices beyond the cashier's limit need an approval token.
                $approvals = app(ApprovalService::class);
                if ($approvals->enabled((int) $storeId)) {
                    $products->loadMissing(['salesTax', 'tax']);
                }
                $basket = $approvals->basketDiscount($itemsData, $products, $barcodes, CustomerPrice::priceMap($customerId ? (int) $customerId : null), $taxInclusive);
                $approval = null;
                if (! $offline) {
                    $approval = $approvals->authorizeDiscount($user, (int) $storeId, $basket, $request->input('approvalToken'));
                } elseif ($approvals->enabled((int) $storeId) && ($limit = $approvals->limitFor($user, (int) $storeId)['max_discount_percent']) !== null && $basket['max_percent'] > $limit + 0.001) {
                    // The till blocks this offline; it can still happen if the limit was lowered meanwhile.
                    $offline['issues'][] = ['type' => 'discount_above_limit', 'discount_percent' => $basket['max_percent'], 'limit_percent' => $limit,
                        'message' => "Discount of {$basket['max_percent']}% is above this cashier's {$limit}% limit and had no approval."];
                }

                // POS Old prices always include the tax. On the other screens each line says whether its price does, as its tax
                // in Master > Tax was set when the line was added; a line that says nothing has the tax added on top (see LineTax).
                $itemsData = array_map(fn ($item) => [...$item, 'taxInclusive' => $taxInclusive || filter_var($item['taxInclusive'] ?? false, FILTER_VALIDATE_BOOLEAN)], $itemsData);
                $subtotal = 0;
                $taxTotal = 0;
                $discountTotal = 0;
                $totalQty = 0;
                foreach ($itemsData as $item) {
                    $qty = (float) $item['qty'];
                    $price = (float) $item['price'];
                    $disc = (float) ($item['discount'] ?? 0);
                    $taxRate = (float) ($item['tax'] ?? 0);

                    // Discount first, then tax: tax is on the price after the discount, and every line is rounded to the
                    // paisa, so the bill is the sum of its lines as the POS screen shows it.
                    $lineSub = max(0, round(($qty * $price) - $disc, 2));
                    ['tax' => $lineTax, 'net' => $lineNet] = LineTax::split($lineSub, $taxRate, $item['taxInclusive']);

                    $subtotal += $lineNet;
                    $taxTotal += $lineTax;
                    $discountTotal += $disc;
                    $totalQty += $qty;
                }

                $subtotal = round($subtotal, 2);
                $taxTotal = round($taxTotal, 2);
                $grandTotal = round($subtotal + $taxTotal, 2);
                $netPayable = max(0, $grandTotal - $creditAmount);

                $cashAmount = (float) $request->input('cashAmount', 0);
                $cardAmount = (float) $request->input('cardAmount', 0);
                $upiAmount = (float) $request->input('upiAmount', 0);
                $isCredit = $request->boolean('isCredit');
                // Loyalty points the customer redeems pay part of the bill (approved by the customer's OTP or a
                // supervisor). Offline tills cannot redeem: the balance lives on the server.
                $loyaltyCustomer = $customerId ? Customer::where('id', $customerId)->lockForUpdate()->first() : null;
                $redeem = $offline ? null : app(LoyaltyRedemption::class)->authorize($user, (int) $storeId, $loyaltyCustomer, $request->input('loyaltyRedeem'), $netPayable);
                $loyaltyAmount = (float) ($redeem['amount'] ?? 0);
                // Gift vouchers, credit notes and coupons pay part of the bill too, up to what is still due after loyalty points.
                if ($offline && $request->input('vouchers')) {
                    throw ValidationException::withMessages(['vouchers' => 'Vouchers, credit notes and coupons cannot be used on a bill saved offline.']);
                }
                $giftCredits = app(GiftCreditService::class);
                $voucherUses = $giftCredits->authorize((int) $storeId, $request->input('vouchers'), (float) $grandTotal, max(0, $netPayable - $loyaltyAmount));
                $voucherAmount = round(array_sum(array_column($voucherUses, 'amount')), 2);
                $paid = $cashAmount + $cardAmount + $upiAmount + $loyaltyAmount + $voucherAmount;
                $change = max(0, $paid - $netPayable);
                if ($request->input('saleSaveAs') === 'paid_settled' && ! $isCredit && round($paid, 2) < round($netPayable, 2)) {
                    throw ValidationException::withMessages(['cashAmount' => 'Full payment is required to save a paid invoice.']);
                }
                // What goes on the customer's account beyond the user's credit limit needs an approval (a separate token
                // from the discount one: one bill can need both). Offline tills cannot sell on credit at all.
                $creditApproval = $isCredit && ! $offline
                    ? $approvals->authorizeCredit($user, (int) $storeId, max(0, $netPayable - $paid), $request->input('creditApprovalToken'))
                    : null;

                $paymentMode = $isCredit || $paid <= 0
                    ? ($isCredit ? 'CREDIT' : 'UNSETTLED')
                    : ($cashAmount > 0 ? 'CASH' : ($cardAmount > 0 ? 'CARD' : ($upiAmount > 0 ? 'UPI' : ($loyaltyAmount > 0 || ! $voucherUses ? 'LOYALTY' : GiftCreditService::PAYMENT_MODE[$voucherUses[0]['credit']->kind]))));

                // After the counter's cash closing (Sales Customisation), the bill belongs to the next business date.
                $business = $offline ? null : app(BusinessDate::class)->forCounter((int) $storeId, $counter?->id);
                $businessDay = $business && $business['shifted'] ? Carbon::parse($business['date']) : null;
                $invoiceNo = $offline['invoice_no'] ?? DocumentNumberService::resolve($request, (int) $storeId, 'INV', $businessDay);

                $sale = new PosSale([
                    'store_id' => $storeId,
                    'counter_id' => $counter?->id,
                    'counter_name' => $counter->value ?? $counter?->config_value,
                    'customer_id' => $customerId,
                    'user_id' => $user->id ?? 1,
                    'invoice_no' => $invoiceNo,
                    'sale_date' => $offline['billed_at'] ?? ($business ? app(BusinessDate::class)->stamp($business) : now()),
                    'billed_at' => $offline['billed_at'] ?? now(),
                    'offline_billed_at' => $offline['billed_at'] ?? null,
                    'total_items' => count($itemsData),
                    'total_qty' => $totalQty,
                    'subtotal' => $subtotal,
                    'discount_amount' => $discountTotal,
                    'tax_amount' => $taxTotal,
                    'round_off' => 0,
                    'grand_total' => $grandTotal,
                    'paid_amount' => $paid,
                    'change_amount' => $change,
                    'payment_mode' => $paymentMode,
                    'status' => $isCredit ? 'CREDIT' : ($request->input('saleSaveAs') === 'unsettled' || round($paid, 2) < round($netPayable, 2) ? 'UNSETTLED' : 'PAID'),
                    'is_credit' => $isCredit,
                    'remarks' => $request->input('remarks'),
                    'igst' => $request->boolean('igst'),
                    'place_of_supply_state_id' => $request->input('placeOfSupplyStateId'),
                    'applied_pos_return_id' => $appliedReturn?->id,
                ]);
                if ($offline) {
                    // Day-wise reports read created_at: the bill belongs to the day it was billed.
                    $sale->created_at = $offline['billed_at'];
                }
                $sale->save();

                $shortages = app(PosCheckoutWriter::class)->write($sale, $itemsData, $products, $barcodes, (bool) $offline, ! $offline && StockRules::allowsSaleWithoutStock((int) $storeId));
                if ($offline) {
                    PosOfflineBilling::record((int) $storeId, $invoiceNo);
                    $issues = [...$offline['issues'], ...$shortages];
                    if ($issues) {
                        $sale->forceFill(['sync_review' => $issues])->save();
                        Notification::create(['type' => 'POS_OFFLINE_REVIEW', 'title' => 'Offline bill to check',
                            'message' => "Bill {$sale->bill_no}, billed offline, synced with ".count($issues).' point(s) to check.',
                            'link' => '/sales/offline-bills', 'reference_type' => 'POS_SALE', 'reference_id' => $sale->id, 'store_id' => $storeId]);
                    }
                }
                foreach ([$approval, $creditApproval, $redeem['approval'] ?? null] as $used) {
                    $used?->forceFill(['status' => 'used', 'used_at' => now(), 'pos_sale_id' => $sale->id])->save();
                }
                ($redeem['otp'] ?? null)?->forceFill(['used_at' => now(), 'pos_sale_id' => $sale->id])->save();

                foreach ([
                    ['mode' => 'CASH', 'amount' => $cashAmount, 'extra' => []],
                    ['mode' => 'CARD', 'amount' => $cardAmount, 'extra' => ['card_type_id' => $request->input('cardTypeId')]],
                    ['mode' => 'UPI',  'amount' => $upiAmount,  'extra' => ['upi_provider_id' => $request->input('upiProviderId')]],
                    ['mode' => 'LOYALTY', 'amount' => $loyaltyAmount, 'extra' => []],
                ] as $tender) {
                    if ($tender['amount'] > 0) {
                        PosPayment::create(array_merge([
                            'pos_sale_id' => $sale->id,
                            'payment_mode' => $tender['mode'],
                            'amount' => $tender['amount'],
                            'reference_no' => $request->input('paymentReference'),
                        ], $tender['extra']));
                    }
                }

                $giftCredits->redeem($sale, $voucherUses, $user->id ?? null);
                // A bill paid in full can earn a coupon (the store's rule). Offline bills cannot print one, so they earn none.
                if (! $offline && ! $isCredit && round($paid, 2) >= round($netPayable, 2)) {
                    $couponsUsed = round(collect($voucherUses)->filter(fn ($use) => $use['credit']->kind === GiftCredit::COUPON)->sum('amount'), 2);
                    $giftCredits->issueForSale($request, $sale, (float) $grandTotal, $couponsUsed);
                }

                if ($appliedReturn) {
                    $appliedReturn->update([
                        'credit_applied_to_sale_id' => $sale->id,
                        'credit_applied_at' => now(),
                    ]);
                }

                // CRM: loyalty points (redeemed, then earned on what was paid in money) and a credit-ledger
                // debit for credit sales - mirrors CI4's AddNewSaleTrait/_setup.php, which did this inline in the
                // same POS checkout flow.
                if ($customerId) {
                    $customer = $loyaltyCustomer ?? Customer::where('id', $customerId)->lockForUpdate()->first();
                    if ($customer) {
                        $loyalty = app(LoyaltyLedger::class);
                        if ($redeem) {
                            $loyalty->redeem($sale, $customer, $redeem['points'], $loyaltyAmount, $user->id ?? null);
                        }
                        $loyalty->earn($sale, $customer, $grandTotal - $loyaltyAmount, $user->id ?? null);
                    }

                    if ($customer && $isCredit) {
                        $creditDue = max(0, $netPayable - $paid);
                        $newCreditBalance = (float) $customer->current_balance + $creditDue;
                        CreditLedger::create([
                            'customer_id' => $customerId,
                            'reference_type' => 'POS_SALE',
                            'reference_id' => $sale->id,
                            'debit' => $creditDue,
                            'credit' => 0,
                            'balance' => $newCreditBalance,
                            'description' => "POS sale {$invoiceNo}",
                            'created_by' => $user->id ?? null,
                        ]);
                        $customer->update(['current_balance' => $newCreditBalance]);
                    }
                }

                DB::afterCommit(fn () => \Illuminate\Support\defer(fn () => DashboardBroadcastService::salesUpdated((int) $storeId)));

                PosCheckoutAttempt::complete($attempt, $sale->id);

                return response()->json([
                    'success' => true,
                    'message' => 'Sale completed successfully',
                    'data' => $this->withBillNo($sale->load(self::RECEIPT)),
                ], 201);
            });

            return $response->header('Server-Timing', 'pos-checkout;dur='.round((hrtime(true) - $startedAt) / 1e6, 2));
        } catch (InsufficientStockException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Not enough stock to complete this sale: '.$e->getMessage(),
            ], 422);
        } catch (PosReturnCreditUnavailableException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function withBillNo(PosSale $sale): array
    {
        $data = $sale->toArray();
        $data['bill_no'] = $sale->bill_no;
        $data['applied_return_no'] = $sale->applied_pos_return_id ? ('RR/'.$sale->applied_pos_return_id) : null;
        // Loyalty points on this bill, for the receipt: redeemed, earned (with bonuses) and the balance after the bill.
        $rows = $sale->customer_id ? LoyaltyTransaction::where('pos_sale_id', $sale->id)->whereIn('type', ['REDEEM', 'EARN', 'BONUS'])
            ->orderBy('id')->get(['type', 'points', 'balance_after']) : collect();
        $data['loyalty'] = $rows->isEmpty() ? null : [
            'redeemed' => (int) $rows->where('type', 'REDEEM')->sum('points'),
            'earned' => (int) $rows->whereIn('type', ['EARN', 'BONUS'])->sum('points'),
            'balance' => (int) $rows->last()->balance_after,
        ];
        // Who the bill is for and where it is supplied, for a GST invoice. The same rule as GSTR-1.
        if ($data['customer'] ?? null) {
            $data['customer'] = ConfigurationNames::fill([$data['customer']], ['city' => 'city'])[0];
        }
        $data['place_of_supply'] = $this->placeOfSupply($sale);
        // Gift vouchers, credit notes and coupons the bill used, for the receipt.
        $data['vouchers'] = app(GiftCreditService::class)->usedOnSale($sale->id);
        // Coupons the bill earned, printed at the foot of the receipt.
        $data['coupons_issued'] = app(GiftCreditService::class)->issuedOnSale($sale->id);

        return $data;
    }

    /** "33-Tamil Nadu": the state of the customer's GSTIN, on an inter-state bill the chosen or the customer's state, else the store's. */
    private function placeOfSupply(PosSale $sale): ?string
    {
        $customer = $sale->customer;
        $ofGstin = GstStates::isGstin($customer?->gstin) ? GstStates::fromGstin($customer->gstin) : null;
        $store = Store::find($sale->store_id, ['id', 'gstin', 'state', 'state_code']);
        $chosen = $sale->igst && $sale->place_of_supply_state_id ? GstStates::code(SystemConfiguration::whereKey($sale->place_of_supply_state_id)->value('value')) : null;

        return GstStates::label($ofGstin ?? ($sale->igst ? ($chosen ?? GstStates::code($customer?->state)) : null)
            ?? GstStates::fromGstin($store?->gstin) ?? GstStates::code($store?->state_code) ?? GstStates::code($store?->state));
    }

    public function destroy(int|string $id)
    {
        DB::transaction(function () use ($id) {
            // The bill is locked before anything is checked: a second cancel, or a return of the same bill, waits
            // here and then sees what the first one did.
            $sale = PosSale::with(['appliedReturn', 'items'])->whereKey($id)->lockForUpdate()->first();
            abort_unless((bool) $sale, 404, 'This bill was not found. It may be cancelled already.');
            // Cancelling restores every sold unit, so a bill that already had items returned would put those
            // units back twice (and leave the refund on the books). Return the rest of the bill instead.
            abort_if(PosReturn::where('pos_sale_id', $sale->id)->where('status', '!=', 'CANCELLED')->exists(), 422,
                'This bill has returns against it, so it cannot be cancelled. Return the remaining items instead.');

            // Services (stitching, alteration) took nothing from stock, so nothing goes back.
            $services = Product::whereIn('id', $sale->items->pluck('product_id'))->where('is_service', true)->pluck('id');
            $productCosts = Product::whereIn('id', $sale->items->pluck('product_id'))->pluck('cost_price', 'id');
            foreach ($sale->items->whereNotIn('product_id', $services)->groupBy(fn ($item) => $item->product_id.':'.($item->variant_id ?: 0)) as $items) {
                $item = $items->first();
                $quantity = (float) $items->sum('quantity');
                // A sale reversal only ever increments stock back, so this
                // can't itself throw InsufficientStockException.
                $this->stockService->adjust(
                    storeId: (int) $sale->store_id,
                    productId: (int) $item->product_id,
                    variantId: $item->variant_id ? (int) $item->variant_id : null,
                    delta: $quantity,
                    referenceType: 'POS_SALE',
                    referenceId: $sale->id,
                    // Back at what the goods cost, as on a return.
                    costPrice: $quantity > 0 ? $items->sum(fn ($line) => ((float) $line->cost_price ?: (float) $productCosts->get($line->product_id)) * (float) $line->quantity) / $quantity : 0,
                );

                // Undo whatever the sale did to the scanned barcode - a
                // no-op for PACK/CUT (their shared barcode was never
                // deactivated), reactivates the specific unit for PIECE.
            }
            Barcode::whereIn('id', $sale->items->pluck('barcode_id')->filter()->unique())->update(['is_active' => true]);

            if ($sale->applied_pos_return_id) {
                PosReturn::where('id', $sale->applied_pos_return_id)->update([
                    'credit_applied_to_sale_id' => null,
                    'credit_applied_at' => null,
                ]);
            }

            // Reverse whatever loyalty/credit-ledger effects this sale
            // caused, symmetric with the stock reversal above.
            if ($sale->customer_id) {
                $customer = Customer::where('id', $sale->customer_id)->lockForUpdate()->first();

                if ($customer) {
                    // Points earned on the bill are taken back and points it used are given back (both kept as rows).
                    app(LoyaltyLedger::class)->reverseSale($sale, $customer, auth()->id());
                }

                $creditEntry = CreditLedger::where('reference_type', 'POS_SALE')->where('reference_id', $sale->id)->first();
                if ($customer && $creditEntry) {
                    // Only what is still owed on the bill comes off the balance. What Settlement collected came off it then.
                    $owed = round(min((float) $creditEntry->debit, $sale->remaining_amount), 2);
                    $customer->update(['current_balance' => round((float) $customer->current_balance - $owed, 2)]);
                    if ($owed >= (float) $creditEntry->debit) {
                        $creditEntry->delete();
                    } elseif ($owed > 0) {
                        CreditLedger::create(['customer_id' => $customer->id, 'reference_type' => 'POS_SALE_CANCEL', 'reference_id' => $sale->id,
                            'debit' => 0, 'credit' => $owed, 'balance' => $customer->current_balance,
                            'description' => "POS sale {$sale->invoice_no} cancelled", 'created_by' => auth()->id()]);
                    }
                }
            }

            // Vouchers, credit notes and coupons the bill used are given back (the use rows stay, marked reversed).
            app(GiftCreditService::class)->reverseSale($sale);
            // Coupons the bill earned are cancelled unless they were already used.
            app(GiftCreditService::class)->cancelIssuedOnSale($sale);

            ChangeLog::keep($sale);
            $sale->payments()->delete();
            $sale->items()->delete();
            $sale->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Sale deleted successfully',
        ]);
    }

    /** A salesperson by sticker (EMP-<id>), employee code or phone: the store's active employees. */
    public function salesmanLookup(Request $request)
    {
        $code = (string) ($request->input('employeeCode') ?? $request->input('code') ?? $request->input('query') ?? '');
        $employee = app(Salespeople::class)->resolve($code);
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'No salesperson with this code in this store.'], 404);
        }

        return response()->json(['success' => true, 'data' => app(Salespeople::class)->present($employee)]);
    }

    /** The date this counter bills on now (Sales Customisation > Billing date after cash closing). */
    public function billingDate(Request $request)
    {
        $storeId = (int) $this->resolveStoreId($request, 1);
        $counterId = PosCounter::find($request->user()?->counter_id, $storeId)?->id;
        $state = app(BusinessDate::class)->forCounter($storeId, $counterId);

        $business = app(BusinessDate::class);

        return response()->json(['success' => true, 'data' => [...collect($state)->except('since')->all(),
            'can_change' => $state['mode'] === 'manual' && $business->mayChange($request->user(), $storeId),
            'max_date' => BusinessDate::today()->addDays(BusinessDate::MAX_DAYS_AHEAD)->toDateString()]]);
    }

    /** Manual mode: the tenant admin (or a user they allow) sets this counter's billing date, today up to a week ahead. */
    public function setBillingDate(Request $request)
    {
        $request->validate(['date' => ['required', 'string', 'regex:/^(today|tomorrow|\d{4}-\d{2}-\d{2})$/']]);
        $storeId = (int) $this->resolveStoreId($request, 1);
        $counterId = PosCounter::find($request->user()?->counter_id, $storeId)?->id;
        $state = app(BusinessDate::class)->setForCounter($request->user(), $storeId, $counterId, (string) $request->input('date'));

        return response()->json(['success' => true, 'message' => 'Billing date set to '.Carbon::parse($state['date'])->format('j M').'.',
            'data' => [...collect($state)->except('since')->all(), 'can_change' => true,
                'max_date' => BusinessDate::today()->addDays(BusinessDate::MAX_DAYS_AHEAD)->toDateString()]]);
    }

    /** The store's active salespeople, loaded once by the POS so a sticker scan resolves at once (and offline). */
    public function salespeople()
    {
        return response()->json(['success' => true, 'data' => app(Salespeople::class)->active()]);
    }

    public function summaryReport(Request $request)
    {
        $storeId = $request->input('company_id') ?: $this->resolveStoreId($request, 1);
        $mode = $request->input('mode');

        // Fallback for simple dashboard summary if mode is omitted
        if (! $mode) {
            $today = BusinessDay::today();
            $totalSales = PosSale::where('store_id', $storeId)->whereBetween('sale_date', BusinessDay::range($today))->sum('grand_total');
            $totalBills = PosSale::where('store_id', $storeId)->whereBetween('sale_date', BusinessDay::range($today))->count();

            $tenderTotals = PosPayment::whereHas('posSale', function ($q) use ($storeId, $today) {
                $q->where('store_id', $storeId)->whereBetween('sale_date', BusinessDay::range($today));
            })
                ->selectRaw('payment_mode, SUM(amount) as total')
                ->groupBy('payment_mode')
                ->pluck('total', 'payment_mode');

            $cashSales = (float) ($tenderTotals['CASH'] ?? 0);
            $cardSales = (float) ($tenderTotals['CARD'] ?? 0);
            $upiSales = (float) ($tenderTotals['UPI'] ?? 0);

            return response()->json([
                'success' => true,
                'data' => [
                    'date' => $today,
                    'total_sales' => (float) $totalSales,
                    'total_bills' => (int) $totalBills,
                    'cash_sales' => (float) $cashSales,
                    'card_sales' => (float) $cardSales,
                    'upi_sales' => (float) $upiSales,
                ],
            ]);
        }

        // Full Multi-Mode Aggregate Summary
        $from = $request->input('from') ?: now(BusinessDay::tz())->subDays(30)->toDateString();
        $to = $request->input('to') ?: BusinessDay::today();

        $query = PosSale::with(['appliedReturn', 'settlement', 'customer', 'store', 'user:id,name', 'items.product', 'items.barcode:id,barcode', 'payments'])
            ->where('sale_date', '>=', BusinessDay::start($from))
            ->where('sale_date', '<=', BusinessDay::end($to));

        if ($request->filled('company_id')) {
            $query->where('store_id', $request->input('company_id'));
        }

        $sales = $query->orderBy('sale_date')->orderBy('id')->get();

        $rows = [];
        // The India day: the times are saved in UTC, so a bill made at 1 at night has the day before in them.
        $dayOf = fn (PosSale $sale) => Carbon::parse($sale->sale_date ?? $sale->created_at)->setTimezone(BusinessDay::tz())->toDateString();

        switch ($mode) {
            case 'location_summary':
                $grouped = $sales->groupBy(fn ($s) => $s->store?->name ?: ('Location '.($s->store_id ?: 1)));
                $sNo = 1;
                $totQty = 0;
                $totDisc = 0;
                $totTaxable = 0;
                $totTax = 0;
                $totRound = 0;
                $totNet = 0;
                foreach ($grouped as $locName => $groupSales) {
                    $qty = $groupSales->sum(fn ($s) => $s->items->sum('quantity'));
                    $disc = $groupSales->sum('discount_amount');
                    $tax = $groupSales->sum('tax_amount');
                    $round = $groupSales->sum('round_off');
                    $net = $groupSales->sum('grand_total');
                    $taxable = max(0, $net - $tax);

                    $totQty += $qty;
                    $totDisc += $disc;
                    $totTaxable += $taxable;
                    $totTax += $tax;
                    $totRound += $round;
                    $totNet += $net;

                    $rows[] = [
                        'id' => 'loc_'.$sNo,
                        's_no' => $sNo++,
                        'location_name' => $locName,
                        'sale_qty' => (float) $qty,
                        'discount' => (float) $disc,
                        'addnl_discount' => 0.0,
                        'taxable_amount' => (float) round($taxable, 2),
                        'sale_tax' => (float) round($tax, 2),
                        'rounding' => (float) round($round, 2),
                        'net_amount' => (float) round($net, 2),
                    ];
                }
                if (count($rows) > 0) {
                    $rows[] = [
                        'id' => '__total__',
                        's_no' => 'Total',
                        'location_name' => 'Total',
                        'sale_qty' => (float) $totQty,
                        'discount' => (float) round($totDisc, 2),
                        'addnl_discount' => 0.0,
                        'taxable_amount' => (float) round($totTaxable, 2),
                        'sale_tax' => (float) round($totTax, 2),
                        'rounding' => (float) round($totRound, 2),
                        'net_amount' => (float) round($totNet, 2),
                    ];
                }
                break;

            case 'company_summary':
                $grouped = $sales->groupBy(fn ($s) => $s->store?->name ?: 'Main Store');
                $sNo = 1;
                $totQty = 0;
                $totDisc = 0;
                $totTaxable = 0;
                $totTax = 0;
                $totRound = 0;
                $totNet = 0;
                foreach ($grouped as $compName => $groupSales) {
                    $qty = $groupSales->sum(fn ($s) => $s->items->sum('quantity'));
                    $disc = $groupSales->sum('discount_amount');
                    $tax = $groupSales->sum('tax_amount');
                    $round = $groupSales->sum('round_off');
                    $net = $groupSales->sum('grand_total');
                    $taxable = max(0, $net - $tax);

                    $totQty += $qty;
                    $totDisc += $disc;
                    $totTaxable += $taxable;
                    $totTax += $tax;
                    $totRound += $round;
                    $totNet += $net;

                    $rows[] = [
                        'id' => 'comp_'.$sNo,
                        's_no' => $sNo++,
                        'company' => $compName,
                        'sale_qty' => (float) $qty,
                        'discount' => (float) $disc,
                        'addnl_discount' => 0.0,
                        'taxable_amount' => (float) round($taxable, 2),
                        'sale_tax' => (float) round($tax, 2),
                        'rounding' => (float) round($round, 2),
                        'net_amount' => (float) round($net, 2),
                    ];
                }
                if (count($rows) > 0) {
                    $rows[] = [
                        'id' => '__total__',
                        's_no' => 'Total',
                        'company' => 'Total',
                        'sale_qty' => (float) $totQty,
                        'discount' => (float) round($totDisc, 2),
                        'addnl_discount' => 0.0,
                        'taxable_amount' => (float) round($totTaxable, 2),
                        'sale_tax' => (float) round($totTax, 2),
                        'rounding' => (float) round($totRound, 2),
                        'net_amount' => (float) round($totNet, 2),
                    ];
                }
                break;

            case 'date_summary':
                $grouped = $sales->groupBy($dayOf);
                $sNo = 1;
                $totQty = 0;
                $totDisc = 0;
                $totTaxable = 0;
                $totTax = 0;
                $totRound = 0;
                $totNet = 0;
                foreach ($grouped as $dateStr => $groupSales) {
                    $qty = $groupSales->sum(fn ($s) => $s->items->sum('quantity'));
                    $disc = $groupSales->sum('discount_amount');
                    $tax = $groupSales->sum('tax_amount');
                    $round = $groupSales->sum('round_off');
                    $net = $groupSales->sum('grand_total');
                    $taxable = max(0, $net - $tax);

                    $totQty += $qty;
                    $totDisc += $disc;
                    $totTaxable += $taxable;
                    $totTax += $tax;
                    $totRound += $round;
                    $totNet += $net;

                    $rows[] = [
                        'id' => 'date_'.$sNo,
                        's_no' => $sNo++,
                        'sale_date' => $dateStr,
                        'sale_qty' => (float) $qty,
                        'discount' => (float) $disc,
                        'addnl_discount' => 0.0,
                        'taxable_amount' => (float) round($taxable, 2),
                        'sale_tax' => (float) round($tax, 2),
                        'rounding' => (float) round($round, 2),
                        'net_amount' => (float) round($net, 2),
                    ];
                }
                if (count($rows) > 0) {
                    $rows[] = [
                        'id' => '__total__',
                        's_no' => 'Total',
                        'sale_date' => 'Total',
                        'sale_qty' => (float) $totQty,
                        'discount' => (float) round($totDisc, 2),
                        'addnl_discount' => 0.0,
                        'taxable_amount' => (float) round($totTaxable, 2),
                        'sale_tax' => (float) round($totTax, 2),
                        'rounding' => (float) round($totRound, 2),
                        'net_amount' => (float) round($totNet, 2),
                    ];
                }
                break;

            case 'bill_summary':
            case 'gst_bill_summary':
            case 'bill_tax_summary':
                $sNo = 1;
                $totQty = 0;
                $totDisc = 0;
                $totTaxable = 0;
                $totTax = 0;
                $totRound = 0;
                $totNet = 0;
                foreach ($sales as $sale) {
                    $qty = $sale->items->sum('quantity');
                    $disc = (float) $sale->discount_amount;
                    $tax = (float) $sale->tax_amount;
                    $round = (float) $sale->round_off;
                    $net = (float) $sale->grand_total;
                    $taxable = max(0, $net - $tax);
                    $gstId = $sale->customer?->gstin ?: null;

                    if ($mode === 'gst_bill_summary' && ! $gstId) {
                        continue;
                    }

                    $pmt = $sale->payments->pluck('payment_mode')->unique()->implode(', ') ?: ($sale->payment_mode ?: 'CASH');

                    $totQty += $qty;
                    $totDisc += $disc;
                    $totTaxable += $taxable;
                    $totTax += $tax;
                    $totRound += $round;
                    $totNet += $net;

                    $rows[] = [
                        'id' => 'bill_'.$sale->id,
                        's_no' => $sNo++,
                        'bill_no' => $sale->invoice_no ?: $sale->id,
                        'sale_at' => $sale->sale_date ?? $sale->created_at,
                        'customer_name' => $sale->customer?->name ?: ($sale->customer_name ?: 'Walk-in Customer'),
                        'gst_id' => $gstId,
                        'sale_qty' => (float) $qty,
                        'discount' => (float) $disc,
                        'addnl_discount' => 0.0,
                        'taxable_amount' => (float) round($taxable, 2),
                        'sale_tax' => (float) round($tax, 2),
                        'rounding' => (float) round($round, 2),
                        'net_amount' => (float) round($net, 2),
                        'payment' => $pmt,
                    ];
                }
                break;

            case 'discount_bills':
                $sNo = 1;
                foreach ($sales as $sale) {
                    $disc = (float) $sale->discount_amount;
                    if ($disc <= 0) {
                        continue;
                    }
                    $net = (float) $sale->grand_total;

                    $rows[] = [
                        'id' => 'disc_'.$sale->id,
                        's_no' => $sNo++,
                        'bill_no' => $sale->invoice_no ?: $sale->id,
                        'sale_at' => $sale->sale_date ?? $sale->created_at,
                        'customer_name' => $sale->customer?->name ?: ($sale->customer_name ?: 'Walk-in Customer'),
                        'total_discount' => (float) $disc,
                        'addnl_discount' => 0.0,
                        'net_amount' => (float) round($net, 2),
                    ];
                }
                break;

            case 'bill_detail':
                $billNo = $request->input('billNo');
                $targetSale = $sales->first(function ($s) use ($billNo) {
                    $inv = str_replace('SB/', '', $billNo);

                    return $s->invoice_no == $billNo || $s->invoice_no == $inv || $s->id == $inv || $s->bill_no === $billNo;
                });
                if ($targetSale) {
                    foreach ($targetSale->items as $idx => $item) {
                        $rows[] = [
                            'id' => 'item_'.($item->id ?? $idx),
                            'bill_no' => $targetSale->invoice_no ?: $targetSale->id,
                            'sale_at' => $targetSale->sale_date ?? $targetSale->created_at,
                            'barcode' => $item->barcode?->barcode ?: ($item->product?->barcode ?: '-'),
                            'product_name' => $item->product?->name ?: ($item->getAttribute('product_name') ?: '-'),
                            'qty' => (float) ($item->quantity ?? 1),
                            'price' => (float) ($item->selling_price ?? 0),
                            'tax_perc' => (float) ($item->tax_rate ?? 0),
                            'discount' => (float) ($item->discount ?? 0),
                            'total' => (float) ($item->subtotal ?? 0),
                            'bill_status' => $targetSale->status ?: 'completed',
                        ];
                    }
                }
                break;

            case 'day_metrics':
                $day = $request->input('day') ?: $from;
                $daySales = $sales->filter(fn ($s) => $dayOf($s) === $day);
                $billsCount = $daySales->count();
                $qtySum = $daySales->sum(fn ($s) => $s->items->sum('quantity'));
                $grossSum = $daySales->sum(fn ($s) => $s->subtotal + $s->discount_amount);
                $discSum = $daySales->sum('discount_amount');
                $taxSum = $daySales->sum('tax_amount');
                $netSum = $daySales->sum('grand_total');

                $cashColl = $daySales->sum(fn ($s) => $s->payments->where('payment_mode', 'CASH')->sum('amount') - $s->change_amount);
                $cardColl = $daySales->sum(fn ($s) => $s->payments->where('payment_mode', 'CARD')->sum('amount'));
                $upiColl = $daySales->sum(fn ($s) => $s->payments->where('payment_mode', 'UPI')->sum('amount'));

                $rows = [
                    ['detail' => 'Total Bills Count', 'value' => $billsCount],
                    ['detail' => 'Total Quantity Sold', 'value' => (float) $qtySum],
                    ['detail' => 'Gross Value (INR)', 'value' => (float) round($grossSum, 2)],
                    ['detail' => 'Total Discount (INR)', 'value' => (float) round($discSum, 2)],
                    ['detail' => 'Total Tax Amount (INR)', 'value' => (float) round($taxSum, 2)],
                    ['detail' => 'Net Sales Total (INR)', 'value' => (float) round($netSum, 2)],
                    ['detail' => 'Cash Collections (INR)', 'value' => (float) round($cashColl, 2)],
                    ['detail' => 'Card Collections (INR)', 'value' => (float) round($cardColl, 2)],
                    ['detail' => 'UPI Collections (INR)', 'value' => (float) round($upiColl, 2)],
                    ['detail' => 'Average Bill Value (INR)', 'value' => (float) round($billsCount > 0 ? ($netSum / $billsCount) : 0, 2)],
                ];
                break;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'mode' => $mode,
                'from' => $from,
                'to' => $to,
                'total' => count($rows),
                'rows' => $rows,
            ],
        ]);
    }

    public function lastReceipt(Request $request)
    {
        $storeId = $this->resolveStoreId($request, 1);
        $sale = PosSale::with(['settlement', 'customer', 'user:id,name', ...self::RECEIPT])
            ->where('store_id', $storeId)
            ->latest('id')
            ->first();

        return response()->json([
            'success' => true,
            'data' => $sale ? $this->withBillNo($sale) : null,
        ]);
    }

    public function lookupSale(Request $request)
    {
        $billNo = $request->input('bill_no') ?? $request->input('invoice_no');
        $sale = PosSale::with(['settlement', 'customer', 'user:id,name', ...self::RECEIPT])
            ->billNumber((string) $billNo)
            ->get();
        abort_if($sale->count() > 1, 422, 'Select a store before looking up this bill number.');
        $sale = $sale->first();

        if (! $sale) {
            return response()->json([
                'success' => false,
                'message' => 'Sale record not found for bill: '.$billNo,
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $sale,
        ]);
    }

    public function sessionSummary(Request $request)
    {
        return $this->summaryReport($request);
    }

    public function touchSalesNextBillNo(Request $request)
    {
        return $this->nextBillNo($request);
    }
}
