<?php

namespace App\Services\Inventory;

use App\Exceptions\InsufficientStockException;
use App\Models\Stock;
use App\Models\StockBatch;
use App\Models\StockBatchAllocation;
use App\Models\StockTransaction;
use Illuminate\Support\Facades\DB;

/**
 * The single place every warehouse controller should go through to change
 * a stock quantity. Before this existed, DirectPurchase/InventoryEntry/
 * PurchaseInvoice/PurchaseReturn/StockOutward each hand-rolled their own
 * slightly-different version of "read quantity, add/subtract, save" with
 * no row lock (a race under concurrent requests could silently lose an
 * update) and inconsistent (or missing) audit-trail logging. Routing every
 * call through here fixes both at once, and keeps `available_quantity`
 * (quantity - allocated_quantity) in sync, which nothing previously did.
 */
class StockService
{
    /**
     * Apply $delta (positive = stock in, negative = stock out) to the
     * store+product(+variant) stock row, inside its own locked transaction,
     * and record one StockTransaction audit row for it. Throws
     * InsufficientStockException instead of allowing quantity to go
     * negative - callers should catch it and return a 422. A sale in a store
     * that sells without stock passes $allowNegative: the quantity may then go
     * below zero, and the next receipt settles that shortfall first.
     */
    public function adjust(
        int $storeId,
        int $productId,
        ?int $variantId,
        float $delta,
        string $referenceType,
        ?int $referenceId,
        float $costPrice = 0,
        ?int $userId = null,
        bool $allowNegative = false,
    ): Stock {
        return DB::transaction(function () use ($storeId, $productId, $variantId, $delta, $referenceType, $referenceId, $costPrice, $userId, $allowNegative) {
            $stock = $this->lockOrCreateStock($storeId, $productId, $variantId);

            return $this->applyDelta($stock, $delta, $referenceType, $referenceId, $costPrice, $userId, $allowNegative);
        });
    }

    /**
     * Corrects what a document received of one variant, from $booked to $quantity, and what it cost (null leaves that).
     * Only the difference moves, so this works after some of the goods are sold; fewer than were sold is refused.
     */
    public function amendReceipt(
        int $storeId,
        int $productId,
        ?int $variantId,
        float $booked,
        float $quantity,
        ?float $costPrice,
        string $referenceType,
        int $referenceId,
        ?int $userId = null,
    ): void {
        DB::transaction(function () use ($storeId, $productId, $variantId, $booked, $quantity, $costPrice, $referenceType, $referenceId, $userId) {
            $delta = round($quantity - $booked, 3);
            $stock = abs($delta) > 0.0005 ? $this->lockOrCreateStock($storeId, $productId, $variantId) : null;
            $batches = StockBatch::where('variant_id', $variantId ?? 0)->where('store_id', $storeId)->where('reference_type', $referenceType)->where('reference_id', $referenceId);
            if ($stock) {
                $cost = $costPrice ?? (float) (clone $batches)->latest('id')->value('cost_price');
                $this->applyDelta($stock, $delta, $referenceType, $referenceId, $cost, $userId);
            }
            $own = $batches->lockForUpdate()->get();
            if ($delta < 0) {
                // What is taken off a receipt was never sold: its own batches were received that much smaller.
                $movement = StockTransaction::where('reference_type', $referenceType)->where('reference_id', $referenceId)
                    ->where('variant_id', $variantId)->where('type', 'OUT')->max('id');
                foreach (StockBatchAllocation::where('stock_transaction_id', $movement)->whereIn('stock_batch_id', $own->modelKeys())->get() as $taken) {
                    $batch = $own->find($taken->stock_batch_id);
                    $batch->received_qty = max(0, (float) $batch->received_qty - (float) $taken->quantity);
                    $batch->save();
                    $taken->delete();
                }
            }
            $received = (float) $own->sum('received_qty');
            if ($costPrice !== null && $received > 0) {
                $average = $own->sum(fn ($batch) => (float) $batch->received_qty * (float) $batch->cost_price) / $received;
                if (abs($average - $costPrice) >= 0.005) {
                    StockBatch::whereKey($own->modelKeys())->update(['cost_price' => $costPrice]);
                }
            }
        });
    }

    /** Must be called from inside a transaction - see adjust(). */
    private function lockOrCreateStock(int $storeId, int $productId, ?int $variantId): Stock
    {
        $stock = Stock::where('store_id', $storeId)
            ->where('product_id', $productId)
            ->where('variant_id', $variantId)
            ->lockForUpdate()
            ->first();

        if ($stock) {
            return $stock;
        }

        // Create-then-lock: a plain create() isn't covered by the
        // lockForUpdate() above (it runs before the row exists), but since
        // we're already inside this transaction no other caller can see or
        // touch this row until we commit, so a fresh SELECT ... FOR UPDATE
        // here is just for consistency, not strictly required for safety.
        $stock = Stock::create([
            'store_id' => $storeId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'quantity' => 0,
            'allocated_quantity' => 0,
            'available_quantity' => 0,
        ]);

        return Stock::where('id', $stock->id)->lockForUpdate()->first();
    }

    /** Must be called on a $stock already locked by lockOrCreateStock() in the current transaction. */
    private function applyDelta(
        Stock $stock,
        float $delta,
        string $referenceType,
        ?int $referenceId,
        float $costPrice,
        ?int $userId,
        bool $allowNegative = false,
    ): Stock {
        $before = (float) $stock->quantity;
        $after = $before + $delta;

        // Only a stock-out can be refused; a receipt onto negative stock is settling an earlier sale.
        if ($delta < 0 && $after < -0.0005 && ! $allowNegative) {
            throw new InsufficientStockException((int) $stock->product_id, max(0, $before), -$delta);
        }
        if ($delta < 0 && ! $allowNegative) {
            $after = max(0, $after);
        }

        $stock->quantity = $after;
        $stock->available_quantity = $after - (float) $stock->allocated_quantity;
        $stock->save();

        $transaction = StockTransaction::create([
            'store_id' => $stock->store_id,
            'product_id' => $stock->product_id,
            'variant_id' => $stock->variant_id,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'type' => $delta >= 0 ? 'IN' : 'OUT',
            'quantity' => abs($delta),
            'before_qty' => $before,
            'after_qty' => $after,
            'cost_price' => $costPrice,
            'created_by' => $userId,
        ]);

        if ($stock->variant_id && abs($delta) > 0.0005) {
            if ($delta > 0) {
                $this->receiveBatch((int) $stock->variant_id, (int) $stock->store_id, $delta, $referenceType, $referenceId, $costPrice, $before);
            } else {
                $this->depleteBatches((int) $stock->variant_id, (int) $stock->store_id, abs($delta), $transaction->id, $referenceType, $referenceId);
            }
        }

        return $stock;
    }

    /**
     * A positive delta is either a genuine new receipt (create a batch) or
     * a document reversing its own earlier OUT movement (e.g. deleting a
     * POS sale gives its stock back) - in the reversal case this must
     * restore the exact batch(es) that sale originally depleted, not mint a
     * brand new "receipt" batch under the sale's reference. Distinguished
     * by how much this exact (reference_type, reference_id, variant) still
     * has out, and whether its OUT transactions have allocation records.
     */
    private function receiveBatch(
        int $variantId,
        int $storeId,
        float $delta,
        string $referenceType,
        ?int $referenceId,
        float $costPrice,
        float $before = 0,
    ): void {
        $prior = StockTransaction::where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->where('variant_id', $variantId)
            ->where('store_id', $storeId);
        // This receipt's own movement is written already. What the document still has out is what it can give back;
        // a document that has nothing out (a purchase taken back and booked again) is a new receipt.
        $stillOut = (float) (clone $prior)->where('type', 'OUT')->sum('quantity') - ((float) (clone $prior)->where('type', 'IN')->sum('quantity') - $delta);
        if ($stillOut > 0.0005) {
            $allocations = StockBatchAllocation::whereIn('stock_transaction_id', $prior->where('type', 'OUT')->select('id'))->orderByDesc('id')->get();
            if ($allocations->isNotEmpty()) {
                $giveBack = min($delta, $stillOut);
                $delta -= $giveBack;
                foreach ($allocations as $allocation) {
                    $batch = StockBatch::whereKey($allocation->stock_batch_id)->lockForUpdate()->first();
                    // Never more than the batch lacks: an earlier line of this document may have given it back already.
                    $back = $batch ? min($giveBack, (float) $allocation->quantity, (float) $batch->received_qty - (float) $batch->remaining_qty) : 0;
                    if ($back <= 0.0005) {
                        continue;
                    }
                    $batch->increment('remaining_qty', $back);
                    $giveBack -= $back;
                }
                $delta += max(0, $giveBack); // No batch lacks it: it goes on the shelf as its own.
            }
        }

        // Goods already sold without stock are settled first; only what is left goes on the shelf as a batch.
        $onShelf = $delta - min($delta, max(0, -$before));
        if ($onShelf <= 0.0005) {
            return;
        }
        StockBatch::create([
            'variant_id' => $variantId,
            'store_id' => $storeId,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'received_qty' => $onShelf,
            'remaining_qty' => $onShelf,
            'cost_price' => $costPrice,
            'received_at' => now(),
        ]);
    }

    /**
     * FIFO sell-through ledger for a variant's OUT movement. If this exact
     * document previously created a batch (e.g. a Direct Purchase being
     * edited/deleted after its stock was applied), that batch is unwound
     * first - it's the same document undoing its own receipt, not a new
     * sale - before falling back to oldest-batch-first for any remainder.
     */
    private function depleteBatches(
        int $variantId,
        int $storeId,
        float $qty,
        int $transactionId,
        string $referenceType,
        ?int $referenceId,
    ): void {
        $remaining = $qty;

        // One batch for each line the document received this variant on.
        $ownBatches = StockBatch::where('variant_id', $variantId)
            ->where('store_id', $storeId)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->where('remaining_qty', '>', 0)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($ownBatches as $ownBatch) {
            $remaining = $this->depleteBatch($ownBatch, $remaining, $transactionId);
        }

        if ($remaining <= 0.0005) {
            return;
        }

        // received_at alone isn't a strict order - two batches created in
        // the same second (common for back-to-back purchase entries) tie,
        // so id (always insertion-ordered) breaks the tie deterministically.
        $batches = StockBatch::where('variant_id', $variantId)
            ->where('store_id', $storeId)
            ->where('remaining_qty', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($batches as $batch) {
            if ($remaining <= 0.0005) {
                break;
            }
            $remaining = $this->depleteBatch($batch, $remaining, $transactionId);
        }

        // If $remaining > 0 here, open batches don't fully cover this OUT
        // movement (e.g. stock predates batch-tracking) - the aggregate
        // stocks.quantity check in applyDelta() already guards against the
        // OUT itself being invalid, so this is just untracked older stock.
    }

    private function depleteBatch(StockBatch $batch, float $remaining, int $transactionId): float
    {
        $take = min($remaining, (float) $batch->remaining_qty);
        if ($take <= 0) {
            return $remaining;
        }

        $batch->remaining_qty = (float) $batch->remaining_qty - $take;
        $batch->save();

        StockBatchAllocation::create([
            'stock_batch_id' => $batch->id,
            'stock_transaction_id' => $transactionId,
            'quantity' => $take,
        ]);

        return $remaining - $take;
    }
}
