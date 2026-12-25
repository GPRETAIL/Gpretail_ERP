<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Warehouse\GenerateBarcodeRequest;
use App\Http\Requests\Warehouse\GenerateBarcodesRequest;
use App\Models\Barcode;
use App\Models\DirectPurchase;
use App\Models\DirectPurchaseItem;
use App\Models\InventoryEntry;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockOutwardItem;
use App\Models\Store;
use App\Services\Inventory\DirectPurchaseStock;
use App\Services\Inventory\ItemLocatorService;
use App\Services\Inventory\VariantResolverService;
use App\Services\Settings\ChangeLog;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BarcodeController extends Controller
{
    public function __construct(
        private readonly VariantResolverService $variantResolver,
        private readonly PaginationService $paginationService
    ) {}

    /* ─────────────────────────────────────────────────────────────
     * GET /api/barcodes
     * Supports ?direct_purchase_id=X  or  ?transport_entry_id=X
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

    public function index(Request $request)
    {
        $query = Barcode::with([
            'product.brand',
            'product.category',
            'variant',
            'directPurchase:id,supplier_name,invoice_no,purchase_date',
        ]);

        // --- Source filters (warehouse workflows) ---
        if ($request->filled('direct_purchase_id')) {
            $query->where('direct_purchase_id', $request->input('direct_purchase_id'));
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

        DB::transaction(function () use (
            $request, $directPurchaseId, $inventoryEntryId, $codeType, $prefix, &$created, &$skipped, &$productCache
        ) {

            foreach ($request->input('items', []) as $item) {
                $sourceItemId = $item['sourceItemId'] ?? null;
                $dpItemId = $item['directPurchaseItemId'] ?? null;
                $jumpDetailIndex = isset($item['jumpDetailIndex']) ? (int) $item['jumpDetailIndex'] : null;
                $invEntryId = $item['inventoryEntryId'] ?? $inventoryEntryId;
                $inventoryItemId = $item['inventoryItemId'] ?? null;
                // Labels the receiving store prints for goods that arrived on a transfer.
                $transferItemId = $item['stockOutwardItemId'] ?? null;
                $transferId = $transferItemId ? StockOutwardItem::withoutGlobalScopes()->whereKey($transferItemId)->value('stock_outward_id') : null;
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
                $colorName = $item['colorName'] ?? $item['color_name'] ?? null;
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

                    $variant = $this->variantResolver->resolve(
                        productId: (int) $productId,
                        brandId: $brandId ? (int) $brandId : null,
                        sizeName: $size,
                        colorId: $colorId ? (int) $colorId : null,
                        designNo: $designNo,
                    );
                    $variantId = $variant->id;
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
            app(DirectPurchaseStock::class)->applyIfReady($purchase, $request->user()?->id);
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

    /* ─────────────────────────────────────────────────────────────
     * PUT /api/barcodes/source-item
     * Updates the direct_purchase_item or inventory_entry_item with
     * revised attributes (product, brand, size, mrp, etc.) before
     * barcode generation or after editing in the grid.
     * ───────────────────────────────────────────────────────────── */
    public function updateSourceItem(Request $request)
    {
        $dpItemId = $request->input('directPurchaseItemId');
        $jumpDetailIndex = $request->input('jumpDetailIndex');
        $inventoryItemId = $request->input('inventoryItemId');

        $productId = $request->input('productId');
        $brandId = $request->input('brandId');
        $size = $request->input('size');
        $styleId = $request->input('styleId');
        $designNo = $request->input('designNo');
        $materialId = $request->input('materialId');
        $patternId = $request->input('patternId');
        $sleeveId = $request->input('sleeveId');
        $fitId = $request->input('fitId');
        $typeId = $request->input('typeId');
        $colorId = $request->input('colorId');
        $mrp = $request->input('mrp');
        $discountPerc = $request->input('discountPerc', 0);

        $purchase = $dpItemId ? DirectPurchase::find(DirectPurchaseItem::whereKey($dpItemId)->value('direct_purchase_id')) : null;
        $save = function () use (
            $dpItemId, $jumpDetailIndex,
            $productId, $brandId, $size, $styleId, $designNo,
            $materialId, $patternId, $sleeveId, $fitId, $typeId, $colorId,
            $mrp, $discountPerc
        ) {
            // Update direct purchase item
            if ($dpItemId) {
                $dpItem = DirectPurchaseItem::find($dpItemId);
                if ($dpItem) {
                    $updates = array_filter([
                        'product_id' => $productId ?: null,
                        'brand_id' => $brandId ?: null,
                        'color_id' => $colorId ?: null,
                        'size' => $size ?: null,
                        'design_no' => $designNo ?: null,
                        'cost' => $mrp ?: null,
                    ], fn ($v) => $v !== null);

                    if ($jumpDetailIndex !== null) {
                        // Update jump_details[jumpDetailIndex]
                        $jumpDetails = $dpItem->jump_details ?? [];
                        if (isset($jumpDetails[$jumpDetailIndex])) {
                            $jumpDetails[$jumpDetailIndex] = array_merge($jumpDetails[$jumpDetailIndex], array_filter([
                                'productId' => $productId,
                                'brandId' => $brandId,
                                'colorId' => $colorId,
                                'size' => $size,
                                'designNo' => $designNo,
                                'styleId' => $styleId,
                                'materialId' => $materialId,
                                'patternId' => $patternId,
                                'sleeveId' => $sleeveId,
                                'fitId' => $fitId,
                                'typeId' => $typeId,
                                'mrp' => $mrp,
                                'saleDiscountPerc' => $discountPerc,
                            ], fn ($v) => $v !== null && $v !== ''));
                            $dpItem->jump_details = $jumpDetails;
                            $dpItem->save();
                        }
                    } else {
                        $dpItem->fill($updates)->save();
                    }
                }
            }

            // Update any existing barcodes for this item
            if ($dpItemId) {
                $labels = Barcode::where('direct_purchase_item_id', $dpItemId)
                    ->when($jumpDetailIndex !== null, fn ($q) => $q->where('jump_detail_index', $jumpDetailIndex));
                $this->noteLabelPrice((clone $labels)->get(['id', 'barcode', 'product_name', 'mrp', 'discount_perc']), $mrp, $discountPerc);
                $labels->update(array_filter([
                    'product_id' => $productId ?: null,
                    'size' => $size ?: null,
                    'design_no' => $designNo ?: null,
                    'mrp' => $mrp ?: null,
                    'discount_perc' => $discountPerc,
                ], fn ($v) => $v !== null));
            }
        };
        $purchase ? ChangeLog::edit($purchase, $save) : DB::transaction($save);

        return response()->json([
            'success' => true,
            'message' => 'Item updated successfully',
        ]);
    }

    /** The price on printed labels is what the counter sells at, so a change of it goes into the change log. */
    private function noteLabelPrice(Collection $labels, mixed $mrp, mixed $discount): void
    {
        $first = $labels->first();
        $money = fn ($value) => number_format((float) $value, 2, '.', '');
        $changes = [];
        foreach (['MRP' => [$first?->mrp, $mrp ?: null], 'Discount %' => [$first?->discount_perc, $discount]] as $field => [$from, $to]) {
            if ($first && $to !== null && $money($from) !== $money($to)) {
                $changes[] = ChangeLog::change($field, $money($from), $money($to));
            }
        }
        if ($changes) {
            $more = $labels->count() - 1;
            ChangeLog::write('changed', 'barcodes', (int) $first->id, trim("{$first->barcode} {$first->product_name}").($more ? " and {$more} more" : ''), $changes);
        }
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
        $products = Product::whereIn('id', $productIds)->get(['id', 'cost_price', 'selling_mode'])->keyBy('id');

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

        $picker = $request->boolean('all') && $request->input('view') === 'picker';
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

        return response()->json($payload);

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
