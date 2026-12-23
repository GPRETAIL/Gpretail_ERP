<?php

namespace App\Services\Inventory;

use App\Exceptions\InsufficientStockException;
use App\Models\Barcode;
use App\Models\PhysicalStock;
use App\Models\PhysicalStockCount;
use App\Models\PhysicalStockItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Store > Physical Stock Audit: in_progress (counting) -> review -> completed, or cancelled; a completed one can be reversed.
 *
 * Counting never touches stock. Each count remembers the system stock at that moment, so the difference stays right
 * while billing continues, and approval changes stock by that difference instead of overwriting it.
 *
 * A store with an on-premises server replays every write on the other server. What depends on the stock of the moment
 * (system quantity, moved, amounts applied) is therefore sent with the write and reused there: see $replay.
 */
class StockAuditService
{
    public const REFERENCE = 'PHYSICAL_STOCK';

    public const SCOPES = ['store', 'brand', 'category', 'section'];

    public const DEFAULTS = ['approve_role' => 'supervisor', 'reason_required' => true, 'blind' => true, 'uncounted' => 'keep'];

    private const APPROVERS = ['supervisor', 'manager', 'admin', 'super_admin'];

    /** Lines changed per transaction, so approving a long audit never holds up billing. */
    private const CHUNK = 50;

    public function __construct(private readonly StockService $stock) {}

    /** @return array{approve_role: string, reason_required: bool, blind: bool, uncounted: string} */
    public function settings(int $storeId): array
    {
        $saved = Store::withoutGlobalScopes()->find($storeId)?->stock_audit_settings;

        return [...self::DEFAULTS, ...array_intersect_key((array) $saved, self::DEFAULTS)];
    }

    public function canApprove(User $user, int $storeId): bool
    {
        $rank = array_search($user->role, self::APPROVERS, true);

        return $rank !== false && $rank >= array_search($this->settings($storeId)['approve_role'], self::APPROVERS, true);
    }

    // ── Counting ────────────────────────────────────────────────────────────

    /**
     * Add one scan or typed quantity. A single-piece label counts once per audit.
     *
     * @param  array{code?: ?string, product_id?: ?int, variant_id?: ?int, quantity?: ?float, client_key: string}  $input
     * @param  array{system: float, movement: int, moved: bool}|null  $replay
     * @return array{item: PhysicalStockItem, count: PhysicalStockCount, warning: ?string, replay: array{system: float, movement: int, moved: bool}}
     */
    public function count(PhysicalStock $audit, array $input, ?int $userId, ?array $replay = null): array
    {
        $closed = 'This audit is not open for counting.';
        if ($audit->status !== 'in_progress') {
            throw ValidationException::withMessages(['status' => $closed]);
        }
        $target = $this->resolve($audit, $input, $replay !== null);
        // Made before the transaction (as "not counted" until a count is saved), so inside it every row is locked before anything is read.
        $itemId = PhysicalStockItem::firstOrCreate(
            ['physical_stock_id' => $audit->id, 'line_key' => $target['product_id'].':'.($target['variant_id'] ?: 0)],
            ['product_id' => $target['product_id'], 'variant_id' => $target['variant_id'], 'system_qty' => 0, 'counted_qty' => 0, 'difference_qty' => 0, 'recount' => true],
        )->id;

        return DB::transaction(function () use ($audit, $input, $userId, $replay, $target, $itemId, $closed) {
            $this->expect($audit, ['in_progress'], $closed, shared: true);
            DB::table('physical_stock_items')->where('id', $itemId)->lockForUpdate()->value('id');
            $now = $replay ?? $this->snapshot($audit->store_id, $target['product_id'], $target['variant_id']);
            $item = PhysicalStockItem::findOrFail($itemId);
            $seen = PhysicalStockCount::with('item')->where('physical_stock_id', $audit->id)->where('client_key', $input['client_key'])->first();
            if ($seen) {
                return ['item' => $seen->item, 'count' => $seen, 'warning' => null,
                    'replay' => ['system' => (float) $seen->item->system_qty, 'movement' => (int) $seen->item->last_movement_id, 'moved' => (bool) $seen->item->moved]];
            }
            $counts = PhysicalStockCount::where('physical_stock_item_id', $item->id)->whereNull('voided_at');
            if ($target['barcode_id'] && (clone $counts)->where('barcode_id', $target['barcode_id'])->exists()) {
                throw ValidationException::withMessages(['code' => 'This label is already counted in this audit.']);
            }

            $first = ! (clone $counts)->exists();
            $moved = $replay ? $replay['moved'] : (! $first && ($item->moved || $now['movement'] !== (int) $item->last_movement_id));
            $count = PhysicalStockCount::create([
                'physical_stock_id' => $audit->id, 'physical_stock_item_id' => $item->id, 'barcode_id' => $target['barcode_id'],
                'quantity' => $target['quantity'], 'client_key' => $input['client_key'], 'counted_by' => $userId,
            ]);
            $item->fill(['system_qty' => $now['system'], 'last_movement_id' => $now['movement'], 'moved' => $moved, 'recount' => false, 'decision' => null]);
            $this->total($item);

            return ['item' => $item, 'count' => $count, 'warning' => $target['warning'],
                'replay' => ['system' => $now['system'], 'movement' => $now['movement'], 'moved' => $moved]];
        }, 3);
    }

    /** Take back one count. The last count of an item puts the item back under "Not counted". */
    public function undo(PhysicalStock $audit, PhysicalStockCount $count): void
    {
        DB::transaction(function () use ($audit, $count) {
            $this->expect($audit, ['in_progress'], 'This audit is not open for counting.', shared: true);
            DB::table('physical_stock_items')->where('id', $count->physical_stock_item_id)->lockForUpdate()->value('id');
            $item = PhysicalStockItem::findOrFail($count->physical_stock_item_id);
            PhysicalStockCount::whereKey($count->id)->whereNull('voided_at')->update(['voided_at' => now()]);
            if (! PhysicalStockCount::where('physical_stock_item_id', $item->id)->whereNull('voided_at')->exists()) {
                $item->fill(['recount' => true, 'moved' => false]);
            }
            $this->total($item);
        }, 3);
    }

    /**
     * The stock and its newest movement, read together under the stock row's lock. Plain reads in a MariaDB transaction
     * all show the moment of the first one, so callers take their locks before reading anything else. @return array{system: float, movement: int} */
    private function snapshot(int $storeId, int $productId, ?int $variantId): array
    {
        $stock = DB::table('stocks')->where('store_id', $storeId)->where('product_id', $productId)->where('variant_id', $variantId)->lockForUpdate()->first(['quantity']);

        return ['system' => (float) ($stock->quantity ?? 0), 'movement' => $this->newestMovement($storeId, $productId, $variantId)];
    }

    private function newestMovement(int $storeId, int $productId, ?int $variantId, ?string $reference = null): int
    {
        return (int) DB::table('stock_transactions')->where('store_id', $storeId)->where('product_id', $productId)->where('variant_id', $variantId)
            ->when($reference, fn ($q) => $q->where('reference_type', $reference))->max('id');
    }

    private function total(PhysicalStockItem $item): void
    {
        $counted = (float) PhysicalStockCount::where('physical_stock_item_id', $item->id)->whereNull('voided_at')->sum('quantity');
        $item->counted_qty = $counted;
        $item->difference_qty = $item->recount ? 0 : round($counted - (float) $item->system_qty, 3);
        $item->save();
    }

    /**
     * What a scan or a chosen item means, or a plain refusal.
     *
     * @return array{product_id: int, variant_id: ?int, barcode_id: ?int, quantity: float, warning: ?string}
     */
    private function resolve(PhysicalStock $audit, array $input, bool $replay): array
    {
        $refuse = fn (string $message) => throw ValidationException::withMessages(['code' => $message]);
        $quantity = isset($input['quantity']) ? (float) $input['quantity'] : 1.0;
        $code = trim((string) ($input['code'] ?? ''));
        $label = null;
        if (! empty($input['product_id'])) {
            $product = Product::find((int) $input['product_id']);
            $variant = empty($input['variant_id']) ? null : ProductVariant::where('product_id', (int) $input['product_id'])->find((int) $input['variant_id']);
            if (! empty($input['variant_id']) && ! $variant) {
                $refuse('That size does not belong to this product.');
            }
        } else {
            $label = $code === '' ? null : Barcode::where('barcode', $code)->first();
            $variant = $label?->variant_id ? ProductVariant::find($label->variant_id)
                : ($label || $code === '' ? null : ProductVariant::where(fn ($q) => $q->where('barcode', $code)->orWhere('sku', $code))->first());
            $product = $label || $variant ? Product::find($label->product_id ?? $variant->product_id)
                : Product::where(fn ($q) => $q->where('barcode', $code)->orWhere('code', $code)->orWhere('sku', $code))->first();
        }
        if (! $product) {
            $refuse($code === '' ? 'Scan or type a barcode.' : "No product in this store for \"{$code}\".");
        }
        if ($product->is_service) {
            $refuse("{$product->name} is a service, so it has no stock to count.");
        }
        if (! $variant) {
            $choices = $this->sizesInStock($audit->store_id, $product->id);
            if ($choices->count() === 1) {
                $variant = ProductVariant::find($choices->first()['variant_id']);
            } elseif ($choices->count() > 1) {
                // Not a 2xx answer: nothing was counted, so nothing is copied to the store's other server either.
                throw new HttpResponseException(response()->json(['success' => false, 'code' => 'CHOOSE_SIZE', 'message' => "Which size of {$product->name}?",
                    'data' => ['product_id' => $product->id, 'name' => $product->name, 'choices' => $choices->values()]], 409));
            }
        }
        if (! $replay && ! $this->inScope($audit, $product, $variant)) {
            $refuse("{$product->name} is not part of this audit ({$audit->scope['label']}). Put it aside.");
        }
        // One label per piece: made for a purchase, inventory or transfer line of an item sold by the piece.
        $piece = $label && ! in_array(strtoupper((string) ($product->selling_mode ?: 'PIECE')), ['PACK', 'CUT'], true)
            && ($label->direct_purchase_item_id || $label->inventory_item_id || $label->stock_outward_item_id);

        return ['product_id' => $product->id, 'variant_id' => $variant?->id, 'barcode_id' => $piece ? $label->id : null, 'quantity' => $piece ? 1.0 : $quantity,
            'warning' => $piece && ! $label->is_active ? 'Counted, but this label was already sold or sent back. Check the piece.' : null];
    }

    private function sizesInStock(int $storeId, int $productId): Collection
    {
        return DB::table('stocks as s')->join('product_variants as v', 'v.id', '=', 's.variant_id')->leftJoin('sizes as z', 'z.id', '=', 'v.size_id')
            ->where('s.store_id', $storeId)->where('s.product_id', $productId)->orderBy('v.id')->get(['v.id', 'v.sku', 'v.design_no', 'z.name as size'])
            ->map(fn ($row) => ['variant_id' => (int) $row->id, 'label' => trim(implode(' / ', array_filter([$row->size, $row->design_no]))) ?: ($row->sku ?: "Variant {$row->id}")]);
    }

    private function inScope(PhysicalStock $audit, Product $product, ?ProductVariant $variant): bool
    {
        $values = array_map('strval', $audit->scope['ids'] ?? []);

        return match ($audit->scope['type'] ?? 'store') {
            'brand' => in_array((string) ($variant?->brand_id ?: $product->brand_id), $values, true),
            'category' => in_array((string) $product->category_id, $values, true),
            'section' => in_array(mb_strtolower(trim((string) $product->section)), array_map(fn ($v) => mb_strtolower(trim($v)), $values), true),
            default => true,
        };
    }

    /** Stock rows this audit should find: everything in its scope whose stock is not zero. */
    public function expected(PhysicalStock $audit): Builder
    {
        $values = $audit->scope['ids'] ?? [];

        return DB::table('stocks as s')->join('products as p', 'p.id', '=', 's.product_id')->leftJoin('product_variants as v', 'v.id', '=', 's.variant_id')
            ->where('s.store_id', $audit->store_id)->where('s.quantity', '<>', 0)->where('p.is_service', false)
            ->when(($audit->scope['type'] ?? '') === 'brand', fn ($q) => $q->whereIn(DB::raw('COALESCE(v.brand_id, p.brand_id)'), $values))
            ->when(($audit->scope['type'] ?? '') === 'category', fn ($q) => $q->whereIn('p.category_id', $values))
            ->when(($audit->scope['type'] ?? '') === 'section', fn ($q) => $q->whereIn(DB::raw('LOWER(TRIM(p.section))'), array_map(fn ($v) => mb_strtolower(trim($v)), $values)));
    }

    // ── Review ──────────────────────────────────────────────────────────────

    /** Counted lines, then what nobody counted. Quantities and cost are left out by the controller where they must stay hidden. */
    public function lines(PhysicalStock $audit): Collection
    {
        $columns = ['p.name', 'p.code', 'p.section', 'z.name as size', 'v.design_no', DB::raw('COALESCE(NULLIF(v.cost_price, 0), p.cost_price, 0) as cost')];
        $counted = DB::table('physical_stock_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')->leftJoin('sizes as z', 'z.id', '=', 'v.size_id')
            ->where('i.physical_stock_id', $audit->id)->orderBy('p.name')->orderBy('i.id')->get([...$columns, 'i.*']);
        $line = fn ($row, array $more) => ['product_id' => (int) $row->product_id, 'variant_id' => $row->variant_id ? (int) $row->variant_id : null,
            'name' => $row->name, 'code' => $row->code, 'section' => $row->section, 'size' => $row->size, 'design' => $row->design_no, ...$more];
        $lines = $counted->reject(fn ($row) => $row->recount)->map(function ($row) use ($line) {
            $difference = (float) $row->difference_qty;

            return $line($row, ['id' => (int) $row->id, 'system_qty' => (float) $row->system_qty, 'counted_qty' => (float) $row->counted_qty, 'difference_qty' => $difference,
                'value' => round($difference * (float) $row->cost, 2), 'moved' => (bool) $row->moved, 'decision' => $row->decision, 'notes' => $row->notes,
                'applied_qty' => $row->applied_qty === null ? null : (float) $row->applied_qty,
                'result' => $row->not_counted ? 'not_counted' : (abs($difference) < 0.0005 ? 'matched' : ($difference < 0 ? 'short' : 'excess'))]);
        });
        if (! in_array($audit->status, ['in_progress', 'review'], true)) {
            return $lines->values();
        }
        $done = $counted->reject(fn ($row) => $row->recount)->mapWithKeys(fn ($row) => [$row->line_key => true]);
        $again = $counted->filter(fn ($row) => $row->recount)->mapWithKeys(fn ($row) => [$row->line_key => (int) $row->id]);
        $missing = $this->expected($audit)->leftJoin('sizes as z', 'z.id', '=', 'v.size_id')->orderBy('p.name')->orderBy('s.id')
            ->get([...$columns, 's.product_id', 's.variant_id', 's.quantity'])
            ->reject(fn ($row) => isset($done[$row->product_id.':'.($row->variant_id ?: 0)]))
            ->map(fn ($row) => $line($row, ['id' => null, 'system_qty' => (float) $row->quantity, 'counted_qty' => null, 'difference_qty' => -(float) $row->quantity,
                'value' => round(-(float) $row->quantity * (float) $row->cost, 2), 'moved' => false, 'decision' => null, 'notes' => null, 'applied_qty' => null,
                'recount' => isset($again[$row->product_id.':'.($row->variant_id ?: 0)]), 'result' => 'not_counted']));

        return $lines->concat($missing)->values();
    }

    /** Send lines back to be counted again; their counts are set aside and the audit opens for counting. */
    public function recount(PhysicalStock $audit, array $itemIds): int
    {
        return DB::transaction(function () use ($audit, $itemIds) {
            $audit = $this->expect($audit, ['in_progress', 'review'], 'Only an open audit can be counted again.');
            $ids = PhysicalStockItem::where('physical_stock_id', $audit->id)->whereIn('id', $itemIds)->pluck('id');
            if ($ids->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Choose at least one item to count again.']);
            }
            PhysicalStockCount::whereIn('physical_stock_item_id', $ids)->whereNull('voided_at')->update(['voided_at' => now()]);
            PhysicalStockItem::whereIn('id', $ids)->update(['recount' => true, 'moved' => false, 'decision' => 'again', 'counted_qty' => 0, 'difference_qty' => 0]);
            $audit->update(['status' => 'in_progress']);

            return $ids->count();
        });
    }

    /** Accept a count although stock moved meanwhile, leave a line's stock alone, or clear the choice. */
    public function decide(PhysicalStock $audit, array $itemIds, ?string $decision): void
    {
        DB::transaction(function () use ($audit, $itemIds, $decision) {
            $this->expect($audit, ['review'], 'Finish counting first.');
            PhysicalStockItem::where('physical_stock_id', $audit->id)->whereIn('id', $itemIds)->update(['decision' => $decision]);
        });
    }

    public function move(PhysicalStock $audit, array $from, string $to, string $refusal, array $more = []): PhysicalStock
    {
        return DB::transaction(function () use ($audit, $from, $to, $refusal, $more) {
            $audit = $this->expect($audit, $from, $refusal);
            $audit->update(['status' => $to, ...$more]);

            return $audit;
        });
    }

    // ── Approval ────────────────────────────────────────────────────────────

    /**
     * Change stock by the differences found, a few lines per transaction. If it stops halfway the audit stays
     * "approving", and approving again finishes the lines that are left; no line is ever applied twice.
     *
     * @param  array{keys: list<string>, applied: array<string, float|int>}|null  $replay
     * @return array{changed: int, skipped: int, replay: array{keys: list<string>, applied: array<string, float>}}
     */
    public function approve(PhysicalStock $audit, string $uncounted, ?string $reason, ?int $userId, ?array $replay = null): array
    {
        $keys = DB::transaction(function () use ($audit, $uncounted, $reason, $userId, $replay) {
            $fresh = $this->expect($audit, ['review', 'approving'], 'Only an audit waiting for review can be approved.');
            if ($fresh->status === 'approving') {
                return [];
            }
            $items = fn () => PhysicalStockItem::where('physical_stock_id', $fresh->id);
            $undecided = $items()->where('moved', true)->where('recount', false)->whereNull('decision')->count();
            if ($undecided && ! $replay) {
                throw ValidationException::withMessages(['items' => "{$undecided} item(s) were sold or received while being counted. Count them again, use the count, or leave their stock as it is."]);
            }
            $items()->where('recount', true)->delete(); // Nobody counted these again.
            $keys = $replay['keys'] ?? [];
            if ($uncounted === 'zero' && ! $replay) {
                $done = $items()->pluck('line_key')->flip();
                $keys = $this->expected($fresh)->orderBy('s.id')->get(['s.product_id', 's.variant_id'])
                    ->map(fn ($row) => $row->product_id.':'.($row->variant_id ?: 0))->reject(fn ($key) => isset($done[$key]))->values()->all();
            }
            if (! $replay && ! $reason && $this->settings($fresh->store_id)['reason_required']
                && ($keys || $items()->where('difference_qty', '<>', 0)->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', 'accept'))->exists())) {
                throw ValidationException::withMessages(['reason' => 'Give a reason for the differences.']);
            }
            foreach (array_chunk($keys, 500) as $chunk) {
                PhysicalStockItem::insert(array_map(function ($key) use ($fresh) {
                    [$product, $variant] = array_map('intval', explode(':', $key));

                    return ['physical_stock_id' => $fresh->id, 'line_key' => $key, 'product_id' => $product, 'variant_id' => $variant ?: null, 'not_counted' => true,
                        'system_qty' => 0, 'counted_qty' => 0, 'difference_qty' => 0, 'created_at' => now(), 'updated_at' => now()];
                }, $chunk));
            }
            // Matched and left-out lines need no stock change.
            $items()->where('not_counted', false)->where(fn ($q) => $q->where('difference_qty', 0)->orWhere('decision', 'skip'))->update(['applied_qty' => 0]);
            $fresh->update(['status' => 'approving', 'uncounted' => $uncounted, 'reason' => $reason, 'approved_by' => $userId, 'approved_at' => now()]);

            return $keys;
        });

        $applied = [];
        $skipped = 0;
        foreach ($this->pending($audit, 'applied_qty') as $ids) {
            foreach (DB::transaction(fn () => $this->applyLines($audit, $ids, $userId, $replay), 3) as $key => [$quantity, $left]) {
                $applied[$key] = $quantity;
                $skipped += $left ? 1 : 0;
            }
        }
        PhysicalStock::whereKey($audit->id)->where('status', 'approving')->update(['status' => 'completed']);

        return ['changed' => count($applied) - $skipped, 'skipped' => $skipped, 'replay' => ['keys' => $keys, 'applied' => $applied]];
    }

    /** @return array<string, array{float, bool}> line => [quantity applied, left out] */
    private function applyLines(PhysicalStock $audit, array $ids, ?int $userId, ?array $replay): array
    {
        $result = [];
        $products = DB::table('physical_stock_items')->whereIn('id', $ids)->lockForUpdate()->pluck('product_id');
        DB::table('stocks')->where('store_id', $audit->store_id)->whereIn('product_id', $products)->orderBy('id')->lockForUpdate()->pluck('id');
        foreach (PhysicalStockItem::whereIn('id', $ids)->whereNull('applied_qty')->orderBy('product_id')->orderBy('variant_id')->get() as $item) {
            $now = $this->snapshot($audit->store_id, (int) $item->product_id, $item->variant_id);
            if ($item->not_counted) {
                $item->fill(['system_qty' => $now['system'], 'difference_qty' => -$now['system']]);
            }
            $delta = $replay ? (float) ($replay['applied'][$item->line_key] ?? 0) : (float) $item->difference_qty;
            $left = null;
            if (! $replay && ! $item->not_counted
                && $this->newestMovement($audit->store_id, (int) $item->product_id, $item->variant_id, self::REFERENCE) > (int) $item->last_movement_id) {
                [$delta, $left] = [0.0, 'Stock not changed: another audit corrected this item after it was counted here.'];
            }
            if (abs($delta) > 0.0005) {
                try {
                    $this->stock->adjust($audit->store_id, (int) $item->product_id, $item->variant_id, $delta, self::REFERENCE, $audit->id, $this->cost($item), $userId, (bool) $replay);
                } catch (InsufficientStockException) {
                    [$delta, $left] = [0.0, 'Stock not changed: more was sold after the count than was counted. Count this item again in a new audit.'];
                }
            }
            $item->fill(['applied_qty' => $delta, ...($left ? ['decision' => 'skip', 'notes' => $left] : [])])->save();
            $result[$item->line_key] = [$delta, $left !== null];
        }

        return $result;
    }

    /** Undo an approved audit with opposite entries; sales made since stay as they are. */
    public function reverse(PhysicalStock $audit, ?int $userId, bool $replay = false): void
    {
        DB::transaction(function () use ($audit, $userId, $replay) {
            $fresh = $this->expect($audit, ['completed', 'reversing'], 'Only an approved audit can be undone.');
            if (! $fresh->approved_at) {
                throw ValidationException::withMessages(['status' => 'This audit was recorded before approvals existed, so it cannot be undone here.']);
            }
            if ($fresh->status === 'reversing') {
                return;
            }
            $short = $replay ? null : DB::table('physical_stock_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
                ->join('stocks as s', fn ($join) => $join->on('s.product_id', '=', 'i.product_id')->where('s.store_id', $fresh->store_id)
                    ->whereRaw('COALESCE(s.variant_id, 0) = COALESCE(i.variant_id, 0)'))
                ->where('i.physical_stock_id', $fresh->id)->where('i.applied_qty', '>', 0)->whereColumn('s.quantity', '<', 'i.applied_qty')->value('p.name');
            if ($short) {
                throw ValidationException::withMessages(['status' => "Cannot undo: {$short} was added by this audit and has been sold since."]);
            }
            $fresh->update(['status' => 'reversing', 'reversed_by' => $userId, 'reversed_at' => now()]);
        });
        foreach ($this->pending($audit, 'reversed_at') as $ids) {
            DB::transaction(function () use ($audit, $ids, $userId) {
                foreach (PhysicalStockItem::whereIn('id', $ids)->whereNull('reversed_at')->orderBy('product_id')->orderBy('variant_id')->lockForUpdate()->get() as $item) {
                    if (abs((float) $item->applied_qty) > 0.0005) {
                        $this->stock->adjust($audit->store_id, (int) $item->product_id, $item->variant_id, -(float) $item->applied_qty, self::REFERENCE, $audit->id, $this->cost($item), $userId, true);
                    }
                    $item->fill(['reversed_at' => now()])->save();
                }
            }, 3);
        }
        PhysicalStock::whereKey($audit->id)->where('status', 'reversing')->update(['status' => 'reversed']);
    }

    /** @return list<list<int>> ids of the lines still to do, in stock order so two approvals never wait on each other in a circle */
    private function pending(PhysicalStock $audit, string $column): array
    {
        return PhysicalStockItem::where('physical_stock_id', $audit->id)->whereNull($column)->orderBy('product_id')->orderBy('variant_id')
            ->pluck('id')->chunk(self::CHUNK)->map(fn ($ids) => $ids->values()->all())->all();
    }

    private function cost(PhysicalStockItem $item): float
    {
        $variant = $item->variant_id ? (float) DB::table('product_variants')->where('id', $item->variant_id)->value('cost_price') : 0.0;

        return $variant ?: (float) DB::table('products')->where('id', $item->product_id)->value('cost_price');
    }

    private function expect(PhysicalStock $audit, array $statuses, string $refusal, bool $shared = false): PhysicalStock
    {
        // The locking read itself, without the store scope's inner reads (the caller already found this audit in its store):
        // an ordinary read here would fix the transaction's view before the item is locked, and lose counts made meanwhile.
        $query = PhysicalStock::withoutGlobalScopes()->whereKey($audit->id);
        $fresh = ($shared ? $query->sharedLock() : $query->lockForUpdate())->firstOrFail();
        if (! in_array($fresh->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => $refusal]);
        }

        return $fresh;
    }
}
