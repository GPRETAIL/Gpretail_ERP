<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Warehouse\GenerateBarcodeRequest;
use App\Http\Requests\Warehouse\GenerateBarcodesRequest;
use App\Http\Requests\Warehouse\UpdateLabelRowRequest;
use App\Models\AttributeValue;
use App\Models\Barcode;
use App\Models\DirectPurchase;
use App\Models\DirectPurchaseItem;
use App\Models\InventoryEntry;
use App\Models\InventoryEntryItem;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockOutwardItem;
use App\Models\Store;
use App\Services\Inventory\DirectPurchaseStock;
use App\Services\Inventory\ItemLocatorService;
use App\Services\Inventory\LabelRowUpdate;
use App\Services\Inventory\VariantResolverService;
use App\Support\CostFields;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class BarcodeController extends Controller
{
    public function __construct(
        private readonly VariantResolverService $variantResolver,
        private readonly PaginationService $paginationService
    ) {}

    /* ─────────────────────────────────────────────────────────────
     * GET /api/barcodes
     * Supports ?direct_purchase_id=X, ?inventory_entry_id=X  or  ?transport_entry_id=X
     * Also supports ?search, ?all, ?limit
     * ───────────────────────────────────────────────────────────── */
    /**
     * Warehouse > Item Locator: barcodes with their source, product details, prices and live stock and bin.
     * `in_stock=0` also lists barcodes whose product is out of stock.
     */
    public function itemLocator(Request $request, ItemLocatorService $locator)
    {
        $rows = $locator->rows($request->boolean('in_stock', true));

        return response()->json(['success' => true, 'data' => $rows, 'total' => count($rows)]);
    }

    /**
     * Barcode Search & Reprint: the purchases that have labels, newest first, to print a whole invoice again.
     * `source` is the list's own filter, so /barcodes?{source}={source_id} gives the labels. `labels` leaves out
     * pieces that were sold or sent back.
     */
    public function invoices(Request $request)
    {
        $search = trim((string) $request->input('search'));
        $like = "%{$search}%";
        $active = fn ($query) => $query->select(DB::raw(1))->from('barcodes')->where('barcodes.is_active', true);

        $purchases = DirectPurchase::query()
            ->whereExists(fn ($query) => $active($query)->whereColumn('barcodes.direct_purchase_id', 'direct_purchases.id'))
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q->where('invoice_no', 'like', $like)
                ->orWhere('purchase_no', 'like', $like)->orWhere('supplier_name', 'like', $like)))
            ->latest('id')->limit(30)->get(['id', 'invoice_no', 'purchase_no', 'supplier_name', 'purchase_date', 'created_at']);

        $entries = InventoryEntry::query()->with(['invoice:id,invoice_no,invoice_date', 'supplier:id,name'])
            ->where(fn ($query) => $query
                ->whereExists(fn ($q) => $active($q)->whereColumn('barcodes.inventory_entry_id', 'inventory_entries.id'))
                ->orWhereHas('items', fn ($q) => $q->whereExists(fn ($label) => $active($label)->whereColumn('barcodes.inventory_item_id', 'inventory_entry_items.id'))))
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q->where('entry_no', 'like', $like)
                ->orWhereHas('invoice', fn ($invoice) => $invoice->where('invoice_no', 'like', $like))
                ->orWhereHas('supplier', fn ($supplier) => $supplier->where('name', 'like', $like))))
            ->latest('id')->limit(30)->get();

        $counts = Barcode::whereIn('direct_purchase_id', $purchases->modelKeys())->where('is_active', true)
            ->groupBy('direct_purchase_id')->selectRaw('direct_purchase_id, count(*) as labels')->pluck('labels', 'direct_purchase_id');

        $rows = $purchases->map(fn (DirectPurchase $row) => [
            'source' => 'direct_purchase_id',
            'source_id' => $row->id,
            'invoice_no' => $row->invoice_no ?: $row->purchase_no,
            'supplier_name' => $row->supplier_name,
            'date' => $row->purchase_date,
            'labels' => (int) ($counts[$row->id] ?? 0),
            'created_at' => $row->created_at,
        ])->toBase()->concat($entries->map(fn (InventoryEntry $row) => [
            'source' => 'inventory_entry_id',
            'source_id' => $row->id,
            'invoice_no' => $row->invoice?->invoice_no ?: $row->entry_no,
            'supplier_name' => $row->supplier?->name,
            'date' => $row->invoice->invoice_date ?? $row->entry_date,
            'labels' => $this->ofInventoryEntry(Barcode::where('is_active', true), $row->id)->count(),
            'created_at' => $row->created_at,
        ])->toBase());

        return response()->json(['success' => true, 'data' => $rows->sortByDesc('created_at')->take(30)->values()]);
    }

    /** The labels of one LR inventory entry: older ones hold only the item they were made for. */
    private function ofInventoryEntry(Builder $labels, int $entryId): Builder
    {
        return $labels->where(fn ($query) => $query->where('inventory_entry_id', $entryId)
            ->orWhereHas('inventoryItem', fn ($item) => $item->where('inventory_entry_id', $entryId)));
    }

    public function index(Request $request)
    {
        $query = Barcode::with([
            'product.brand',
            'product.category',
            'variant',
            'directPurchase:id,supplier_name,invoice_no,purchase_date',
            'inventoryEntry:id,entry_no,entry_date,invoice_id,supplier_id',
            'inventoryEntry.invoice:id,invoice_no,invoice_date',
            'inventoryEntry.supplier:id,name',
        ]);

        // --- Source filters (warehouse workflows) ---
        if ($request->filled('direct_purchase_id')) {
            $query->where('direct_purchase_id', $request->input('direct_purchase_id'));
        }
        if ($request->filled('inventory_entry_id')) {
            $this->ofInventoryEntry($query, (int) $request->input('inventory_entry_id'));
        }
        if ($request->filled('stock_outward_id')) {
            $query->where('stock_outward_id', (int) $request->input('stock_outward_id'));
        }

        if ($request->filled('transport_entry_id')) {
            // Barcodes linked via inventory_entry → inventory_items that belong to this transport entry
            $teId = $request->input('transport_entry_id');
            // Older warehouse schemas have no transport-to-inventory link.
            // A requested filter must never silently return every barcode.
            if (! Schema::hasColumn('inventory_entries', 'transport_entry_id')) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function ($query) use ($teId) {
                    $query->whereHas('inventoryItem', function ($q) use ($teId) {
                        $q->whereHas('inventoryEntry', function ($q2) use ($teId) {
                            $q2->where('transport_entry_id', $teId);
                        });
                    })->orWhere(function ($q) use ($teId) {
                        // Also match by direct inventory_entry_id stored on the barcode row
                        $q->whereIn('inventory_entry_id', function ($sub) use ($teId) {
                            $sub->select('id')
                                ->from('inventory_entries')
                                ->where('transport_entry_id', $teId);
                        });
                    });
                });
            }
        }

        // --- Text search ---
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('barcode', 'like', "%{$search}%")
                    ->orWhere('batch_no', 'like', "%{$search}%")
                    ->orWhere('product_name', 'like', "%{$search}%")
                    ->orWhereHas('product', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->boolean('all') || in_array($request->input('limit'), ['500', '1000', 500, 1000])) {
            if ($request->input('view') === 'picker') {
                // The selling screens hold every label to match a scan: just what a line needs.
                $query->setEagerLoads([])->select(['id', 'barcode', 'product_id', 'variant_id', 'product_name', 'mrp', 'selling_price', 'final_price', 'is_active',
                    'direct_purchase_item_id', 'inventory_item_id', 'stock_outward_item_id', 'created_at']);
            }
            [$items, $whole] = WholeList::read($query, $request, ['created_at' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $items,
                ...$whole,
            ]);
        }

        $result = $this->paginationService->paginate($query, 'barcodes', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'barcode', 'batch_no', 'created_at'],
        ]);

        return response()->json($result);
    }

    /* ─────────────────────────────────────────────────────────────
     * POST /api/barcodes/generate
     * Body: { directPurchaseId, transportEntryId, companyId, codeType, items[] }
     * Each item: { sourceItemId, directPurchaseItemId, jumpDetailIndex,
     *              inventoryEntryId, inventoryItemId, productId,
     *              productName, size, designNo, colorId, brandId,
     *              mrp, discountPerc, finalPrice, sellingPrice, qty, ... }
     * Returns: { created[], skipped[] }  — each row has sourceItemId + barcode
     * ───────────────────────────────────────────────────────────── */
    public function generate(GenerateBarcodesRequest $request)
    {
        $directPurchaseId = $request->input('directPurchaseId');
        $inventoryEntryId = $request->input('inventoryEntryId');
        $codeType = in_array($request->input('codeType'), ['code', 'barcode'])
                            ? $request->input('codeType') : 'barcode';
        $prefix = $this->resolvePrefix($request);

        $created = [];
        $skipped = [];

        $productCache = [];
        $colorNames = [];
        $purchaseStock = app(DirectPurchaseStock::class);

        DB::transaction(function () use (
            $request, $directPurchaseId, $inventoryEntryId, $codeType, $prefix, $purchaseStock, &$created, &$skipped, &$productCache, &$colorNames
        ) {

            foreach ($request->input('items', []) as $item) {
                $sourceItemId = $item['sourceItemId'] ?? null;
                $dpItemId = $item['directPurchaseItemId'] ?? null;
                $jumpDetailIndex = isset($item['jumpDetailIndex']) ? (int) $item['jumpDetailIndex'] : null;
                $invEntryId = $item['inventoryEntryId'] ?? $inventoryEntryId;
                $inventoryItemId = $item['inventoryItemId'] ?? null;
                // Labels the receiving store prints for goods that arrived on a transfer.
                $transferItemId = $item['stockOutwardItemId'] ?? null;
                $transferItem = $transferItemId ? StockOutwardItem::withoutGlobalScopes()
                    ->whereHas('stockOutward', fn ($transfer) => $transfer->where('target_store_id', $request->attributes->get('store_context_id')))
                    ->find($transferItemId, ['id', 'stock_outward_id', 'received_product_id', 'received_variant_id', 'color_name']) : null;
                if ($transferItemId && ! $transferItem) {
                    throw ValidationException::withMessages(['items' => 'This transfer was not sent to this store. Open it in the store that received it, then print the labels.']);
                }
                $transferId = $transferItem?->stock_outward_id;
                $productId = $item['productId'] ?? null;
                $qty = max(1, (int) ($item['qty'] ?? 1));
                $mrp = (float) ($item['mrp'] ?? 0);
                $sellingPrice = (float) ($item['sellingPrice'] ?? $mrp);
                $discountPerc = (float) ($item['discountPerc'] ?? 0);
                $finalPrice = (float) ($item['finalPrice'] ?? $sellingPrice);
                $productName = $item['productName'] ?? null;
                $size = $item['size'] ?? null;
                $designNo = $item['designNo'] ?? null;
                $colorId = $item['colorId'] ?? $item['color_id'] ?? null;
                $colorName = $item['colorName'] ?? $item['color_name'] ?? $transferItem?->color_name;
                $brandId = $item['brandId'] ?? $item['brand_id'] ?? null;

                // Check if barcodes already exist for this source item
                $existingQuery = Barcode::query();
                if ($directPurchaseId && $dpItemId !== null) {
                    $existingQuery->where('direct_purchase_id', $directPurchaseId)
                        ->where('direct_purchase_item_id', $dpItemId);
                    if ($jumpDetailIndex !== null) {
                        $existingQuery->where('jump_detail_index', $jumpDetailIndex);
                    }
                } elseif ($inventoryItemId) {
                    $existingQuery->where('inventory_item_id', $inventoryItemId);
                } elseif ($transferItemId) {
                    $existingQuery->where('stock_outward_item_id', $transferItemId);
                } else {
                    // Fallback — generate fresh
                    $existingQuery->whereRaw('1=0');
                }

                $existing = $existingQuery->get();
                if ($existing->count() > 0) {
                    foreach ($existing as $row) {
                        $row->setAttribute('sourceItemId', $sourceItemId);
                        $skipped[] = $row;
                    }

                    continue;
                }

                $variantId = null;
                $sellingMode = null;
                if ($productId) {
                    if (! array_key_exists($productId, $productCache)) {
                        $productCache[$productId] = Product::find($productId);
                    }
                    $product = $productCache[$productId];
                    $sellingMode = $product ? strtoupper((string) $product->selling_mode) : null;

                    // The variant the goods are in stock as, so the counter finds the stock of what it scans.
                    [$ownProduct, $ownVariant] = match (true) {
                        (bool) $dpItemId => ($line = DirectPurchaseItem::where('direct_purchase_id', $directPurchaseId)->find($dpItemId)) ? $purchaseStock->variantOf($line, $jumpDetailIndex) : [null, null],
                        (bool) $inventoryItemId => array_values(InventoryEntryItem::find($inventoryItemId)?->only(['product_id', 'variant_id']) ?? [null, null]),
                        default => [$transferItem?->received_product_id, $transferItem?->received_variant_id],
                    };
                    $variantId = $ownVariant && (int) $ownProduct === (int) $productId ? (int) $ownVariant : $this->variantResolver->resolve(
                        productId: (int) $productId,
                        brandId: $brandId ? (int) $brandId : null,
                        sizeName: $size,
                        colorId: $colorId ? (int) $colorId : null,
                        designNo: $designNo === '-' ? null : $designNo, // The page shows a blank design as "-".
                    )->id;
                }

                // PACK/CUT: the barcode is a shelf label for the variant, not
                // the unit - reuse whatever's already active for it instead
                // of reissuing a new label (and a new stock_batches row still
                // gets created by StockService for sell-through tracking,
                // independent of whether a new barcode was printed here).
                if ($variantId && in_array($sellingMode, ['PACK', 'CUT'], true)) {
                    $reusable = Barcode::where('variant_id', $variantId)->where('is_active', true)->first();
                    if ($reusable) {
                        $reusable->setAttribute('sourceItemId', $sourceItemId);
                        $skipped[] = $reusable;

                        continue;
                    }
                    $qty = 1;
                }

                // The Barcode page sends the colour's number; the label keeps its name.
                if ($colorId && ! $colorName) {
                    $colorName = $colorNames[$colorId] ??= AttributeValue::whereKey($colorId)->value('name');
                }

                // Generate $qty unique barcode strings
                $newRows = [];
                for ($i = 0; $i < $qty; $i++) {
                    $barcodeStr = $this->generateUniqueBarcodeString($prefix);

                    $row = Barcode::create([
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'direct_purchase_id' => $directPurchaseId,
                        'direct_purchase_item_id' => $dpItemId,
                        'inventory_entry_id' => $invEntryId,
                        'inventory_item_id' => $inventoryItemId,
                        'stock_outward_id' => $transferId,
                        'stock_outward_item_id' => $transferItemId,
                        'jump_detail_index' => $jumpDetailIndex,
                        'barcode' => $barcodeStr,
                        'batch_no' => 'B'.date('Ymd').'-'.($directPurchaseId ?: $invEntryId ?: $transferId ?: 0),
                        'mrp' => $mrp,
                        'selling_price' => $sellingPrice,
                        'discount_perc' => $discountPerc,
                        'final_price' => $finalPrice,
                        'code_type' => $codeType,
                        'product_name' => $productName,
                        'size' => $size,
                        'design_no' => $designNo,
                        'color_name' => $colorName,
                        'is_active' => true,
                    ]);

                    $row->setAttribute('sourceItemId', $sourceItemId);
                    $row->inventory_item_id = $inventoryItemId;
                    $newRows[] = $row;
                }
                $created = array_merge($created, $newRows);
            }
        });

        // Labelled goods of a direct purchase go into stock now, not when someone later clicks Save.
        if ($directPurchaseId && ($purchase = DirectPurchase::find($directPurchaseId))) {
            $purchaseStock->applyIfReady($purchase, $request->user()?->id);
        }

        $totalCreated = count($created);
        $totalSkipped = count($skipped);

        return response()->json([
            'success' => true,
            'message' => $totalCreated > 0
                ? "Generated {$totalCreated} barcodes successfully".($totalSkipped > 0 ? " ({$totalSkipped} already existed)" : '')
                : "All {$totalSkipped} barcodes already existed",
            'data' => [
                'created' => $created,
                'skipped' => $skipped,
            ],
        ]);
    }

    /** PUT /api/barcodes/source-item: one row of the Barcode page, before or after its labels are made. */
    public function updateSourceItem(UpdateLabelRowRequest $request, LabelRowUpdate $row)
    {
        return response()->json(['success' => true, 'message' => 'Row updated.', 'data' => $row->save($request->validated())]);
    }

    /* ─────────────────────────────────────────────────────────────
     * POST /api/barcodes/generate (legacy single-generate path)
     * Kept for backwards compat with any other consumers
     * ───────────────────────────────────────────────────────────── */
    public function generateSingle(GenerateBarcodeRequest $request)
    {
        $product = Product::find($request->input('product_id'));
        $count = $request->input('quantity', 1);
        $generated = [];
        $prefix = $this->resolvePrefix($request);

        for ($i = 0; $i < $count; $i++) {
            $barcodeStr = $this->generateUniqueBarcodeString($prefix);
            $barcode = Barcode::create([
                'product_id' => $product->id,
                'variant_id' => $request->input('variant_id'),
                'barcode' => $barcodeStr,
                'batch_no' => 'B'.date('Ymd').'-P'.$product->id,
                'mrp' => $product->mrp,
                'selling_price' => $product->selling_price,
                'is_active' => true,
            ]);
            $generated[] = $barcode;
        }

        return response()->json([
            'success' => true,
            'message' => "Generated {$count} barcodes successfully",
            'data' => $generated,
        ]);
    }

    /* ─────────────────────────────────────────────────────────────
     * GET /api/barcodes/source-item?barcode=xxx
     * Lookup a barcode string → return product info
     * ───────────────────────────────────────────────────────────── */
    public function sourceItem(Request $request)
    {
        $barcodeStr = $request->input('barcode');
        $barcode = Barcode::with(['product', 'variant'])->where('barcode', $barcodeStr)->first();

        if (! $barcode) {
            $product = Product::where('barcode', $barcodeStr)->orWhere('code', $barcodeStr)->first();
            if ($product) {
                return response()->json([
                    'success' => true,
                    'data' => [
                        'product_id' => $product->id,
                        'product_name' => $product->name,
                        'code' => $product->code,
                        'barcode' => $product->barcode,
                        'mrp' => $product->mrp,
                        'selling_price' => $product->selling_price,
                    ],
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Barcode not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'barcode_id' => $barcode->id,
                'product_id' => $barcode->product_id,
                'product_name' => $barcode->product?->name,
                'barcode' => $barcode->barcode,
                'mrp' => $barcode->mrp,
                'selling_price' => $barcode->selling_price,
            ],
        ]);
    }

    /**
     * GET /api/barcodes/physical-stock - used by Sales Reports' stock
     * tabs. Previously just aliased index(), returning bare Barcode rows -
     * quantity and cost aren't columns on Barcode at all (a barcode row is
     * a per-unit/per-variant label, not a stock count), so every stock
     * report always showed qty=0/cost=0. Enriches each row with the real
     * current quantity (from Stock, keyed by product+variant) and cost
     * (Product.cost_price - the only cost basis available at this
     * granularity; Barcode itself never recorded a per-unit cost).
     */
    public function physicalStock(Request $request)
    {
        $response = $this->index($request);
        $payload = json_decode($response->getContent(), true);
        $rows = $payload['data'] ?? [];

        $productIds = collect($rows)->pluck('product_id')->filter()->unique()->values();
        $picker = $request->boolean('all') && $request->input('view') === 'picker';
        $products = Product::whereIn('id', $productIds)
            ->when($picker, fn ($query) => $query->with(['salesTax:id,type,rate,extra_fields,sales_price_includes_tax', 'tax:id,type,rate,extra_fields,sales_price_includes_tax']))
            ->get(['id', 'cost_price', 'selling_mode', 'tax_id', 'sales_tax_id'])->keyBy('id');

        $storeId = $this->resolveStoreId($request, 1);
        $storeName = Store::whereKey($storeId)->value('name');
        $stockByKey = Stock::where('store_id', $storeId)
            ->whereIn('product_id', $productIds)
            ->get(['product_id', 'variant_id', 'quantity'])
            ->keyBy(fn ($s) => $s->product_id.':'.($s->variant_id ?? 'null'));
        // Supplier of goods that came in on an inventory entry (a direct purchase carries its own name).
        $entrySuppliers = DB::table('inventory_entries as e')->leftJoin('suppliers as s', 's.id', '=', 'e.supplier_id')
            ->whereIn('e.id', collect($rows)->pluck('inventory_entry_id')->filter()->unique()->values())->pluck('s.name', 'e.id');

        // Its brand, colour, pattern and so on are entered on the inventory entry too.
        $attributes = ['brand', 'color', 'material', 'pattern', 'style', 'sleeve', 'fit', 'type'];
        $entries = InventoryEntry::with(array_map(fn ($name) => "$name:id,name", $attributes))
            ->whereIn('id', collect($rows)->pluck('inventory_entry_id')->filter()->unique()->values())->get()->keyBy('id');

        $enriched = collect($rows)->map(function ($row) use ($picker, $products, $stockByKey, $storeName, $entrySuppliers, $entries) {
            $entry = $entries->get($row['inventory_entry_id'] ?? null);
            // The loaded relation, not a column of the same name (inventory_entries has a `type` column).
            $attribute = fn (string $name) => $entry?->getRelation($name)?->name;
            $product = $products->get($row['product_id'] ?? null);
            $onHand = (float) ($stockByKey->get(($row['product_id'] ?? null).':'.($row['variant_id'] ?? 'null'))->quantity ?? 0);
            // A piece label made for a purchase, inventory or transfer line is one piece: on the shelf until it is
            // sold or sent back (both retire the label). Pack and cut labels, and labels from no line, show the stock.
            $piece = ! in_array(strtoupper((string) ($product->selling_mode ?? 'PIECE')), ['PACK', 'CUT'], true)
                && (! empty($row['direct_purchase_item_id']) || ! empty($row['inventory_item_id']) || ! empty($row['stock_outward_item_id']));
            $row['qty'] = $piece ? (! empty($row['is_active']) && $onHand > 0 ? 1.0 : 0.0) : $onHand;
            $row['cost'] = (float) ($product->cost_price ?? 0);
            if ($picker) {
                // The GST the selling screens charge. Older products only have the single tax.
                $price = collect([$row['final_price'], $row['selling_price'], $row['mrp']])->first(fn ($value) => (float) $value > 0, 0);
                $row['sales_tax_rate'] = ($product?->salesTax ?? $product?->tax)?->rateForPrice((float) $price);
                $row['tax_inclusive'] = (bool) ($product?->salesTax ?? $product?->tax)?->sales_price_includes_tax;

                return $row;
            }
            // Flat names for the stock reports.
            $row['stock'] = $row['qty'];
            $row['batch'] = $row['batch_no'] ?? null;
            $row['company'] = $storeName;
            $row['supplier'] = $row['direct_purchase']['supplier_name'] ?? $entrySuppliers->get($row['inventory_entry_id'] ?? null);
            $row['brand'] = $row['product']['brand']['name'] ?? $attribute('brand');
            $row['category'] = $row['product']['category']['name'] ?? null;
            $row['section'] = $row['product']['section'] ?? null;
            $row['hsn'] = $row['product']['hsn_code'] ?? null;
            $row['colour'] = ($row['color_name'] ?? null) ?: $attribute('color');
            foreach (['material', 'pattern', 'style', 'sleeve', 'fit', 'type'] as $name) {
                $row[$name] = $attribute($name);
            }
            $row['design'] = $row['design_no'] ?? null;
            $row['sale'] = (float) ($row['selling_price'] ?? 0);
            $row['net'] = (float) ($row['final_price'] ?? $row['selling_price'] ?? 0);

            return $row;
        });

        // Enrichment must preserve the source list's cursor/offset metadata.
        $payload['data'] = $enriched->values();

        return CostFields::hide(response()->json($payload), $request->user());

    }

    /* ─────────────────────────────────────────────────────────────
     * Helpers
     * ───────────────────────────────────────────────────────────── */
    /**
     * Resolve the 2-letter barcode prefix from the authenticated user's store.
     * Format: [StoreName[0]][City[0]]  e.g. "SRI BALAJI TEXTILE" + "Chennai" → "SC"
     * Falls back to 'X' for any missing letter.
     */
    private function resolvePrefix(Request $request): string
    {
        $store = null;

        // Try to get store from authenticated user
        $user = Auth::user();
        if ($user && $user->store_id) {
            $store = Store::find($user->store_id);
        }

        // Fallback: use the first active store
        if (! $store) {
            $store = Store::where('is_active', true)->first();
        }

        $nameLetter = $store ? strtoupper(substr(trim($store->name), 0, 1)) : 'X';
        $cityLetter = $store ? strtoupper(substr(trim($store->city ?? $store->state ?? ''), 0, 1)) : 'X';

        $nameLetter = preg_match('/[A-Z]/', $nameLetter) ? $nameLetter : 'X';
        $cityLetter = preg_match('/[A-Z]/', $cityLetter) ? $cityLetter : 'X';

        return $nameLetter.$cityLetter;
    }

    /**
     * Generate a unique barcode string.
     * Format: {prefix}{5-digit sequential number}
     * Example: SC00001, SC00002 … SC99999
     */
    private function generateUniqueBarcodeString(string $prefix = 'XX'): string
    {
        // Find the highest existing number for this prefix
        $latest = Barcode::where('barcode', 'like', $prefix.'%')
            ->where('barcode', 'regexp', '^'.preg_quote($prefix, '/').'[0-9]{5}$')
            ->orderByRaw('CAST(SUBSTRING(barcode, '.(strlen($prefix) + 1).') AS UNSIGNED) DESC')
            ->value('barcode');

        if ($latest) {
            $lastNum = (int) substr($latest, strlen($prefix));
            $nextNum = $lastNum + 1;
        } else {
            $nextNum = 1;
        }

        // Safety: if over 99999 wrap or throw
        if ($nextNum > 99999) {
            $nextNum = rand(1, 99999);
        }

        $candidate = $prefix.str_pad((string) $nextNum, 5, '0', STR_PAD_LEFT);

        // Ensure uniqueness (handles race conditions)
        while (Barcode::where('barcode', $candidate)->exists()) {
            $nextNum++;
            if ($nextNum > 99999) {
                $nextNum = 1;
            }
            $candidate = $prefix.str_pad((string) $nextNum, 5, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
