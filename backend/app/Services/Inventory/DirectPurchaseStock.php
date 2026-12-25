<?php

namespace App\Services\Inventory;

use App\Models\Barcode;
use App\Models\DirectPurchase;
use App\Models\DirectPurchaseItem;
use App\Models\StockBatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A direct purchase's goods go into stock once they are labelled: real barcodes exist and the entry is not a
 * Temporary draft. Called after the purchase is saved and after its barcodes are generated, so stock no longer
 * depends on which status the barcode screen's Save sends. stock_applied makes it happen only once.
 *
 * A line split into sizes ("Jump") is booked size by size, each on its own variant with its own quantity and cost.
 * goods() decides that variant for the booking and for the labels, so the counter finds the stock of what it scans.
 */
class DirectPurchaseStock
{
    public function __construct(private readonly StockService $stockService, private readonly VariantResolverService $variants) {}

    public function applyIfReady(DirectPurchase $purchase, ?int $userId = null): bool
    {
        return DB::transaction(fn () => $this->applyLocked($purchase, $userId));
    }

    private function applyLocked(DirectPurchase $purchase, ?int $userId): bool
    {
        // Under a lock: the barcode screen and the purchase screen can both get here at the same moment.
        $current = DirectPurchase::whereKey($purchase->id)->lockForUpdate()->first();
        if (! $current) {
            return false; // Deleted meanwhile.
        }
        $purchase->setRawAttributes($current->getAttributes(), true);
        if ($purchase->stock_applied || $purchase->invoice_workflow_status === 'temporary') {
            return false;
        }

        // A PACK/CUT repeat purchase never gets its OWN barcode row (BarcodeController::generate() reuses the
        // variant's existing one), so also count a purchase as labelled when the variant of everything on it already
        // has an active barcode.
        $goods = $this->goods($purchase->items()->lockForUpdate()->get());
        $labelled = $purchase->barcodes()->exists()
            || ($goods->isNotEmpty() && $goods->every(
                fn ($row) => $row['variant_id'] && Barcode::where('variant_id', $row['variant_id'])->where('is_active', true)->exists()
            ));
        if (! $labelled) {
            return false;
        }

        foreach ($goods as $row) {
            $this->stockService->adjust((int) $purchase->store_id, $row['product_id'], $row['variant_id'], $row['quantity'],
                'DIRECT_PURCHASE', $purchase->id, $row['cost'], $userId);
        }
        $purchase->update(['stock_applied' => true]);

        return true;
    }

    /**
     * What the lines bring into stock.
     *
     * @param  iterable<DirectPurchaseItem>  $items
     * @return Collection<int, array{product_id: int, variant_id: ?int, quantity: float, cost: float}>
     */
    private function goods(iterable $items): Collection
    {
        $goods = collect();
        foreach ($items as $item) {
            $left = (float) $item->qty;
            foreach ($item->jump_details ?? [] as $index => $size) {
                $quantity = (float) ($size['qty'] ?? 0);
                if ($quantity > 0) {
                    [$productId, $variantId] = $this->variantOf($item, $index);
                    $goods->push(['product_id' => $productId, 'variant_id' => $variantId, 'quantity' => $quantity, 'cost' => (float) ($size['cost'] ?? $item->cost)]);
                    $left -= $quantity;
                }
            }
            // A line without sizes, or pieces of it that no size was given for.
            if ($left > 0.0005) {
                [$productId, $variantId] = $this->variantOf($item);
                $goods->push(['product_id' => $productId, 'variant_id' => $variantId, 'quantity' => $left, 'cost' => (float) $item->cost]);
            }
        }

        return $goods;
    }

    /**
     * The product and variant of a line, or of one of its sizes: what its goods are in stock as, and what its labels carry.
     *
     * @return array{0: int, 1: ?int}
     */
    public function variantOf(DirectPurchaseItem $item, ?int $index = null): array
    {
        $size = $index === null ? null : ($item->jump_details[$index] ?? null);
        if ($size === null) {
            return [(int) $item->product_id, $item->variant_id ? (int) $item->variant_id : null];
        }
        $attributes = $this->attributes($item, $size);

        return [$attributes['productId'], (int) $this->variants->resolve(...$attributes)->id];
    }

    /** @return array{productId: int, brandId: ?int, sizeName: ?string, colorId: ?int, designNo: ?string} a size of the line; what it does not say is the line's */
    private function attributes(DirectPurchaseItem $item, array $size): array
    {
        $id = fn ($value) => $value ? (int) $value : null;

        return ['productId' => (int) (($size['productId'] ?? null) ?: $item->product_id), 'brandId' => $id(($size['brandId'] ?? null) ?: $item->brand_id),
            'sizeName' => ($size['size'] ?? null) ?: $item->size, 'colorId' => $id(($size['colorId'] ?? null) ?: $item->color_id),
            'designNo' => ($size['designNo'] ?? $size['design_no'] ?? null) ?: $item->design_no];
    }

    /**
     * What the purchase has in stock by its own stock movements, whichever way it was booked then. One booked before
     * movements were kept is read from its lines.
     *
     * @return array<string, array{product_id: int, variant_id: ?int, quantity: float}> by product and variant
     */
    public function booked(DirectPurchase $purchase): array
    {
        if (! $purchase->stock_applied) {
            return [];
        }
        $moves = DB::table('stock_transactions')->where('reference_type', 'DIRECT_PURCHASE')->where('reference_id', $purchase->id)
            ->groupBy('product_id', 'variant_id')->selectRaw("product_id, variant_id, SUM(CASE WHEN type = 'IN' THEN quantity ELSE -quantity END) as quantity")->get()
            ->map(fn ($row) => (array) $row);
        if ($moves->isEmpty()) {
            $moves = $purchase->items()->get()->map(fn ($item) => ['product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'quantity' => $item->qty]);
        }
        $booked = [];
        foreach ($moves as $row) {
            $key = $this->key($row);
            $booked[$key] ??= ['product_id' => (int) $row['product_id'], 'variant_id' => $row['variant_id'] ? (int) $row['variant_id'] : null, 'quantity' => 0.0];
            $booked[$key]['quantity'] += (float) $row['quantity'];
        }

        return $booked;
    }

    /**
     * After an edit of a purchase that is in stock: from what was booked to what its lines say now. Only the difference
     * moves, so a purchase can be corrected after some of its goods are sold.
     */
    public function rebook(DirectPurchase $purchase, array $booked, ?int $userId = null): void
    {
        $now = $this->goods($purchase->items()->get())->groupBy(fn ($row) => $this->key($row));
        $keys = [...array_keys($booked), ...$now->keys()->all()];
        sort($keys); // Always in the same order, so two edits cannot wait for each other.
        foreach (array_unique($keys) as $key) {
            $rows = $now->get($key, collect());
            ['product_id' => $productId, 'variant_id' => $variantId] = $booked[$key] ?? $rows->first();
            $quantity = (float) $rows->sum('quantity');
            $cost = $quantity > 0 ? round($rows->sum(fn ($row) => $row['quantity'] * $row['cost']) / $quantity, 2) : null;
            $this->stockService->amendReceipt((int) $purchase->store_id, $productId, $variantId, $booked[$key]['quantity'] ?? 0.0, $quantity,
                $cost, 'DIRECT_PURCHASE', $purchase->id, $userId);
        }
    }

    /** Before a purchase is deleted: exactly what it booked goes out again. */
    public function takeBack(DirectPurchase $purchase, ?int $userId = null): void
    {
        $costs = $purchase->items()->get()->groupBy('product_id')->map(fn ($items) => (float) $items->first()->cost);
        $booked = $this->booked($purchase);
        ksort($booked);
        foreach ($booked as $row) {
            if (abs($row['quantity']) > 0.0005) {
                $this->stockService->adjust((int) $purchase->store_id, $row['product_id'], $row['variant_id'], -$row['quantity'],
                    'DIRECT_PURCHASE', $purchase->id, $costs->get($row['product_id'], 0.0), $userId);
            }
        }
    }

    /** How much of the purchase is sold, by the variant of its lines; a line split into sizes holds those of all its sizes. */
    public function sellThrough(DirectPurchase $purchase): Collection
    {
        $variants = $purchase->items->filter(fn ($item) => (bool) $item->variant_id)->groupBy('variant_id')->map(fn ($items, $own) => $items
            ->flatMap(fn ($item) => array_map(fn ($size) => $this->variants->find(...$this->attributes($item, $size))?->id, $item->jump_details ?? []))
            ->push($own)->filter()->map(fn ($id) => (int) $id)->unique()->values());
        $sold = StockBatch::sellThroughByVariant('DIRECT_PURCHASE', $purchase->id, $variants->flatten());

        return $variants->map(function (Collection $ids) use ($sold) {
            $rows = $ids->map(fn ($id) => $sold->get($id))->filter();

            return $rows->isEmpty() ? null : [...collect(['received_qty', 'remaining_qty', 'sold_qty'])->mapWithKeys(fn ($name) => [$name => $rows->sum($name)])->all(),
                'earliest_received_at' => $rows->min('earliest_received_at')];
        })->filter();
    }

    private function key(array $row): string
    {
        return sprintf('%020d-%020d', $row['product_id'], $row['variant_id'] ?? 0);
    }
}
