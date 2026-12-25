<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Warehouse\StorePurchaseReturnRequest;
use App\Models\Barcode;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\Stock;
use App\Models\Supplier;
use App\Models\Tax;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockService;
use App\Services\Inventory\VariantResolverService;
use App\Services\Settings\ChangeLog;
use App\Support\BusinessDay;
use App\Support\GroupAggregationService;
use App\Support\ListSearch;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseReturnController extends Controller
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly VariantResolverService $variantResolver,
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    /** Everything the list, the opened return and its print show. */
    private const SHOWN = ['supplier', 'store:id,name', 'shipTo:id,name', 'transport:id,name', 'agent:id,name', 'tax:id,name,rate',
        'items.product', 'items.barcode:id,barcode,design_no,product_name', 'creator'];

    private function filteredQuery(Request $request)
    {
        $storeId = $request->header('X-Company-Scope-Id');
        $query = PurchaseReturn::with(self::SHOWN)
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('store_id', $storeId));

        ListSearch::apply($query, $request, [
            'return_no' => 'return_no', 'return_date' => ListSearch::day('return_date'), 'supplier' => 'supplier.name', 'company' => 'store.name',
            'transport' => 'transport.name', 'total_amount' => 'total_amount', 'barcode' => 'items.barcode.barcode',
            'total_qty' => fn ($q, string $text) => $q->whereIn('purchase_returns.id', PurchaseReturnItem::query()->select('purchase_return_id')
                ->groupBy('purchase_return_id')->havingRaw('SUM(quantity) = CAST(? AS DECIMAL(15, 3))', [$text])),
        ], ['return_no', 'supplier', 'company', 'transport', 'barcode']);

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'purchase_returns', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        if ($request->boolean('all') || $request->input('limit') == 500 || $request->input('limit') == 1000) {
            [$items, $whole] = WholeList::read($query, $request, ['return_date' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $items,
                ...$whole,
            ]);
        }

        $result = $this->paginationService->paginate($query, 'purchase_returns', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'return_date', 'return_no', 'grand_total', 'created_at'],
        ]);

        return response()->json($result);
    }

    public function store(StorePurchaseReturnRequest $request)
    {
        $storeId = $this->resolveStoreId($request, 1);

        try {
            $return = DB::transaction(function () use ($request, $storeId) {
                // The labels are locked first: a second return of the same piece waits, and then sees it has gone back.
                $labelIds = array_filter(array_column($request->input('items', []), 'barcode_id'));
                if ($labelIds) {
                    Barcode::query()->whereIn('id', $labelIds)->orderBy('id')->lockForUpdate()->get(['id']);
                }
                $supplierId = $request->input('supplier_id');
                if (! $supplierId) {
                    $defaultSupplier = Supplier::first();
                    $supplierId = $defaultSupplier ? $defaultSupplier->id : 1;
                }

                $returnNo = $request->input('return_no') ?: DocumentNumberService::resolve($request, (int) $storeId, 'PRET');
                $itemsData = $request->input('items', []);

                // Lines picked by barcode can send back no more than that purchase brought in, less what went back already.
                $byBarcode = [];
                foreach ($itemsData as $item) {
                    if (! empty($item['barcode_id'])) {
                        $byBarcode[$item['barcode_id']] = ($byBarcode[$item['barcode_id']] ?? 0) + (float) $item['quantity'];
                    }
                }
                $codes = Barcode::query()->with(['product:id,cost_price,selling_mode', 'directPurchaseItem', 'inventoryItem'])->whereIn('id', array_keys($byBarcode))->get();
                foreach ($codes as $barcode) {
                    $left = $this->returnable($barcode, (int) $storeId)['stock'];
                    if ($byBarcode[$barcode->id] > $left) {
                        throw ValidationException::withMessages(['items' => $left > 0
                            ? "Only {$left} of barcode {$barcode->barcode} can go back to the supplier."
                            : "Barcode {$barcode->barcode} is sold or already returned, so it cannot go back to the supplier."]);
                    }
                }
                // A piece sent back is off the shelf: the counter must not sell its label again.
                $pieceIds = $codes->reject(fn (Barcode $code) => $this->isSharedLabel($code))->pluck('id');
                if ($pieceIds->isNotEmpty()) {
                    Barcode::query()->whereIn('id', $pieceIds)->update(['is_active' => false]);
                }

                $lines = array_map(fn ($item) => $this->lineAmounts($item), $itemsData);
                $packing = round((float) $request->input('packing_price'), 2);
                $packingTax = round($packing * (float) Tax::whereKey($request->input('tax_id'))->value('rate') / 100, 2);
                // 0 without GST, never empty: an empty tax_amount marks a return from before the GST was part of the total.
                $tax = round(array_sum(array_column($lines, 'tax_amount')) + $packingTax, 2);

                $purchaseReturn = PurchaseReturn::create([
                    'store_id' => $storeId,
                    'supplier_id' => $supplierId,
                    'return_no' => $returnNo,
                    'return_date' => $request->input('return_date') ?: BusinessDay::today(),
                    ...$request->only(['type', 'mode', 'stock_location', 'ship_to_store_id', 'agent_id', 'transport_id', 'tax_id', 'lr_no', 'lr_date']),
                    'subtotal' => round(array_sum(array_column($lines, 'gross')), 2),
                    'discount_amount' => round(array_sum(array_column($lines, 'discount_amount')), 2),
                    'packing_price' => $packing,
                    'packing_tax_amount' => $packingTax,
                    'tax_amount' => $tax,
                    'total_amount' => round(array_sum(array_column($lines, 'total')) + $packing + $packingTax, 2),
                    'reason' => $request->input('reason'),
                    'status' => 'COMPLETED',
                    'created_by' => $request->user()->id ?? 1,
                ]);

                foreach ($itemsData as $index => $item) {
                    ['quantity' => $qty, 'rate' => $rate] = $lines[$index];
                    $variantId = $this->variantResolver->resolveFromItemArray($item, (int) $item['product_id']);

                    PurchaseReturnItem::create([
                        'purchase_return_id' => $purchaseReturn->id,
                        'product_id' => $item['product_id'],
                        'variant_id' => $variantId,
                        'barcode_id' => $item['barcode_id'] ?? null,
                        ...Arr::except($lines[$index], 'gross'),
                    ]);

                    // A return sends stock back to the supplier - decrement,
                    // and reject (via InsufficientStockException) rather
                    // than the previous silent max(0, ...) clamp if there
                    // isn't actually that much on hand (or, previously,
                    // silently skip entirely with no stock change AND no
                    // audit row if no stock row existed yet at all).
                    $this->stockService->adjust(
                        storeId: (int) $storeId,
                        productId: (int) $item['product_id'],
                        variantId: $variantId,
                        delta: -$qty,
                        referenceType: 'PURCHASE_RETURN',
                        referenceId: $purchaseReturn->id,
                        costPrice: $rate,
                        userId: $request->user()?->id,
                    );
                }

                return $purchaseReturn;
            });
        } catch (InsufficientStockException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot record this return: '.$e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Purchase return saved.',
            'data' => $return->load(self::SHOWN),
        ], 201);
    }

    /**
     * The amounts of one line, by the rule the page shows: the discount comes off first, GST is on what is left (or is
     * the GST typed for the line), and the line's total holds both.
     *
     * @return array{quantity: float, rate: float, gross: float, discount_perc: float, discount_amount: float, tax_perc: float, tax_amount: float, total: float}
     */
    private function lineAmounts(array $item): array
    {
        $qty = (float) ($item['quantity'] ?? 1);
        $rate = (float) ($item['rate'] ?? $item['cost_price'] ?? 0);
        $discountPerc = (float) ($item['discount_perc'] ?? 0);
        $discount = round($qty * $rate * $discountPerc / 100, 2);
        $base = round($qty * $rate - $discount, 2);
        $taxPerc = (float) ($item['tax_perc'] ?? 0);
        $tax = round((float) ($item['tax_amount'] ?? $base * $taxPerc / 100), 2);

        return ['quantity' => $qty, 'rate' => $rate, 'gross' => round($qty * $rate, 2), 'discount_perc' => $discountPerc, 'discount_amount' => $discount,
            'tax_perc' => $taxPerc, 'tax_amount' => $tax, 'total' => round($base + $tax, 2)];
    }

    public function show(int|string $id)
    {
        $return = PurchaseReturn::with(self::SHOWN)->find($id);

        if (! $return) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase return not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $return,
        ]);
    }

    public function destroy(int|string $id)
    {
        DB::transaction(function () use ($id) {
            // Locked first, so a second delete waits and then finds nothing left to put back.
            $return = PurchaseReturn::whereKey($id)->lockForUpdate()->first();
            abort_unless((bool) $return, 404, 'Purchase return not found');
            foreach ($return->items as $item) {
                // Reversing a return gives stock back - always a safe
                // increment, can't throw InsufficientStockException.
                $this->stockService->adjust(
                    storeId: (int) $return->store_id,
                    productId: (int) $item->product_id,
                    variantId: $item->variant_id ? (int) $item->variant_id : null,
                    delta: (float) $item->quantity,
                    referenceType: 'PURCHASE_RETURN',
                    referenceId: $return->id,
                    costPrice: (float) $item->rate,
                );
            }

            // Pieces that come back from the supplier return to the shelf.
            $pieceIds = Barcode::query()->whereIn('id', $return->items->pluck('barcode_id')->filter())
                ->with('product:id,selling_mode')->get()->reject(fn (Barcode $code) => $this->isSharedLabel($code))->pluck('id');
            if ($pieceIds->isNotEmpty()) {
                Barcode::query()->whereIn('id', $pieceIds)->update(['is_active' => true]);
            }

            ChangeLog::keep($return);
            $return->items()->delete();
            $return->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Purchase return deleted.',
        ]);
    }

    /** Rows for the Purchase Return screen: the labelled goods found by barcode, supplier invoice number or entry number. */
    private function screenStockSearch(Request $request, int $storeId)
    {
        $barcode = trim((string) $request->input('barcode', ''));
        $invoiceNo = trim((string) $request->input('invoiceNo', ''));
        $entryNo = trim((string) $request->input('entryNo', ''));
        if ($barcode === '' && $invoiceNo === '' && $entryNo === '') {
            return response()->json(['success' => true, 'data' => [], 'message' => '']);
        }

        $query = Barcode::query()->with(['product:id,name,cost_price,selling_mode', 'directPurchase', 'directPurchaseItem', 'inventoryEntry.supplier:id,name', 'inventoryItem'])
            ->where(fn ($q) => $q->whereHas('directPurchase', fn ($d) => $d->where('store_id', $storeId))
                ->orWhereHas('inventoryEntry', fn ($e) => $e->where('store_id', $storeId))
                // Labels from no purchase (opening stock, shared pack labels) count only where this store holds the stock.
                ->orWhere(fn ($loose) => $loose->whereNull('direct_purchase_id')->whereNull('inventory_entry_id')));
        if ($barcode !== '') {
            $query->where('barcode', $barcode);
        }
        if ($invoiceNo !== '') {
            $invoiceIds = PurchaseInvoice::query()->where('invoice_no', $invoiceNo)->orWhere('supplier_invoice_no', $invoiceNo)->pluck('id');
            $query->where(fn ($q) => $q->whereHas('directPurchase', fn ($d) => $d->where('invoice_no', $invoiceNo))
                ->orWhereHas('inventoryEntry', fn ($e) => $e->whereIn('invoice_id', $invoiceIds)));
        }
        if ($entryNo !== '') {
            $query->where(fn ($q) => $q->whereHas('directPurchase', fn ($d) => $d->where('purchase_no', $entryNo))
                ->orWhereHas('inventoryEntry', fn ($e) => $e->where('entry_no', $entryNo)));
        }

        $rows = $query->orderBy('id')->limit(500)->get()->map(function (Barcode $code) use ($storeId) {
            $purchase = $code->directPurchase;
            $entry = $code->inventoryEntry;
            $supplierId = $purchase?->supplier_id ?? $entry?->supplier_id;

            return [
                'id' => $code->id,
                'barcodeId' => $code->id,
                'barcode' => $code->barcode,
                'productId' => $code->product_id,
                'productName' => $code->product_name ?: $code->product?->name,
                'designNo' => $code->design_no,
                'stock' => $this->returnable($code, $storeId)['stock'],
                'rate' => $this->returnable($code, $storeId)['rate'],
                'discountPerc' => 0,
                'supplierId' => $supplierId ? (int) $supplierId : null,
                'supplierName' => $purchase?->supplier_name ?? $entry?->supplier?->name,
                'companyId' => $storeId,
                'inventoryItemId' => $code->inventory_item_id,
                'invoiceNo' => $purchase?->invoice_no,
                'entryNo' => $purchase?->purchase_no ?? $entry?->entry_no,
                'interstate' => false,
            ];
        })->filter(fn ($row) => $row['stock'] > 0)->values();

        $what = $barcode !== '' ? 'barcode' : ($invoiceNo !== '' ? 'invoice number' : 'entry number');

        return response()->json(['success' => true, 'data' => $rows, 'message' => $rows->isEmpty() ? "No stock found for this {$what}." : '']);
    }

    /**
     * How many of a labelled purchase can still go back to the supplier, and at what cost. A piece label is one
     * piece: gone once sold (the counter retires it) or already returned. A pack or cut label is shared, so the
     * store's stock of it is the limit.
     */
    private function returnable(Barcode $code, int $storeId): array
    {
        $onHand = (float) Stock::query()->where('store_id', $storeId)->where('product_id', $code->product_id)
            ->where('variant_id', $code->variant_id)->sum('quantity');
        $left = $onHand;
        if (! $this->isSharedLabel($code)) {
            $sent = (float) PurchaseReturnItem::query()->where('barcode_id', $code->id)->sum('quantity');
            $left = $code->is_active && $sent < 1 ? min(1, $onHand) : 0;
        }

        return ['stock' => (int) max(0, floor($left)),
            'rate' => (float) ($code->directPurchaseItem?->cost_price ?? $code->inventoryItem?->unit_price ?? $code->product?->cost_price ?? 0)];
    }

    private function isSharedLabel(Barcode $code): bool
    {
        return in_array(strtoupper((string) $code->product?->selling_mode), ['PACK', 'CUT'], true);
    }

    public function stockSearch(Request $request)
    {
        if ($request->hasAny(['barcode', 'invoiceNo', 'entryNo']) || ! $request->hasAny(['search', 'q'])) {
            return $this->screenStockSearch($request, (int) $this->resolveStoreId($request, 1));
        }

        $search = $request->input('search') ?? $request->input('q') ?? '';
        $storeId = $this->resolveStoreId($request, 1);

        $stocks = Stock::with(['product.brand', 'product.category', 'product.tax'])
            ->where('store_id', $storeId)
            ->whereHas('product', function ($q) use ($search) {
                if ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%");
                }
            })
            ->limit(20)
            ->get();

        $data = $stocks->map(function ($s) {
            return [
                'product_id' => $s->product_id,
                'name' => $s->product?->name,
                'code' => $s->product?->code,
                'barcode' => $s->product?->barcode,
                'unit' => $s->product?->unit,
                'cost_price' => $s->product?->cost_price,
                'selling_price' => $s->product?->selling_price,
                'mrp' => $s->product?->mrp,
                'quantity' => $s->quantity,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }
}
