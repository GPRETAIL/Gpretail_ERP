<?php

namespace App\Services\Pos;

use App\Exceptions\PosReturnNotReturnableException;
use App\Models\Barcode;
use App\Models\CreditLedger;
use App\Models\Customer;
use App\Models\GiftCredit;
use App\Models\PosReturn;
use App\Models\PosReturnItem;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Approvals\ApprovalService;
use App\Services\Crm\LoyaltyLedger;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockService;
use App\Services\Sales\BusinessDate;
use App\Services\Sales\GiftCreditService;
use App\Support\Sales\LineTax;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes a POS return: the returnable quantity is checked against the original bill, the refund is what the customer
 * actually paid for those units, and the stock comes back. Used by POS Return and by POS Old's exchange.
 */
class PosReturnWriter
{
    private const NOTHING = ['quantity' => 0.0, 'discount' => 0.0, 'tax_amount' => 0.0, 'paid' => 0.0];

    public function __construct(private readonly StockService $stockService) {}

    /**
     * @param  array{standalone?: bool, sourcePosSaleId?: int|null, items: list<array>, customerId?: int|null,
     *     customerName?: string|null, customerMobile?: string|null, refundMode?: string, returnReasonId?: int|null, returnReasonName?: string|null, approvalToken?: string|null}  $input
     *
     * @throws PosReturnNotReturnableException when an item is not (or no longer) returnable from the bill
     */
    public function write(Request $request, int $storeId, array $input): PosReturn
    {
        $sourcePosSaleId = $input['sourcePosSaleId'] ?? null;
        $standalone = (bool) ($input['standalone'] ?? false) || ! $sourcePosSaleId;
        $itemsData = $input['items'];

        return DB::transaction(function () use ($request, $storeId, $standalone, $sourcePosSaleId, $itemsData, $input) {
            // The bill is locked before what is left on it is counted: a second return, or a cancel of the same bill,
            // waits here and then sees what the first one did.
            $sale = $standalone ? null : PosSale::with('appliedReturn')->whereKey($sourcePosSaleId)->lockForUpdate()->first();
            if (! $standalone && ! $sale) {
                throw new PosReturnNotReturnableException('This bill was not found. It may be cancelled already.');
            }
            $refundLines = $this->refundLines($sale, $itemsData);
            $totalRefund = round(array_sum(array_column($refundLines, 'paid')), 2);
            // Goods the customer has not paid for yet are not paid back: the refund first comes off what is still owed on
            // the bill, and only the rest is cash or a credit note. An exchange pays for the new bill instead.
            $refundMode = strtoupper((string) ($input['refundMode'] ?? '')) ?: 'CASH';
            $dueAdjusted = $sale && $refundMode !== 'EXCHANGE' ? round(min($totalRefund, $sale->remaining_amount), 2) : 0.0;
            $payBack = round($totalRefund - $dueAdjusted, 2);
            // Refunds above the user's limit, or without the original bill, need an approval token.
            $approval = app(ApprovalService::class)->authorizeRefund($request->user(), $storeId, $totalRefund, $standalone, $input['approvalToken'] ?? null);
            // After the counter's cash closing, the return belongs to the next business date (as a bill would).
            $counterId = PosCounter::find($request->user()?->counter_id, $storeId)?->id;
            $business = app(BusinessDate::class)->forCounter($storeId, $counterId);
            $returnNo = DocumentNumberService::resolve($request, $storeId, 'RET', $business['shifted'] ? Carbon::parse($business['date']) : null);

            $posReturn = PosReturn::create([
                'store_id' => $storeId,
                // The till's counter, so a cash refund comes out of that counter's drawer at Cash Closing.
                'counter_id' => $counterId,
                'pos_sale_id' => $standalone ? null : $sourcePosSaleId,
                'customer_id' => ($input['customerId'] ?? null) ?: PosCustomer::fromTyped($input['customerName'] ?? null, $input['customerMobile'] ?? null),
                'return_no' => $returnNo,
                'return_date' => app(BusinessDate::class)->stamp($business),
                'billed_at' => now(),
                'total_refund' => $totalRefund,
                'due_adjusted' => $dueAdjusted,
                'refund_mode' => $dueAdjusted > 0 && $payBack <= 0 ? PosReturn::MODE_DUE : $refundMode,
                'status' => 'COMPLETED',
                'created_by' => $request->user()->id ?? 1,
                'return_reason_id' => $input['returnReasonId'] ?? null,
                'return_reason_name' => $input['returnReasonName'] ?? null,
                'standalone' => $standalone,
            ]);
            $approval?->forceFill(['status' => 'used', 'used_at' => now(), 'pos_return_id' => $posReturn->id])->save();

            if ($sale && $dueAdjusted > 0) {
                $this->takeOffDue($sale, $posReturn, $dueAdjusted, $request->user()?->id);
            }

            $products = Product::whereIn('id', array_map(fn ($line) => (int) $line['item']['productId'], $refundLines))->get(['id', 'is_service', 'cost_price'])->keyBy('id');
            $variantIds = array_filter(array_map(fn ($line) => $line['line']->variant_id ?? $line['item']['variantId'] ?? null, $refundLines));
            $variantCosts = $variantIds ? ProductVariant::whereIn('id', $variantIds)->pluck('cost_price', 'id') : collect();
            foreach ($refundLines as ['item' => $item, 'line' => $line, 'qty' => $qty, 'price' => $price, 'tax_rate' => $taxRate, 'discount' => $discount, 'tax_amount' => $taxAmount, 'paid' => $paid]) {
                $product = $products->get((int) $item['productId']);
                $variantId = $line->variant_id ?? $item['variantId'] ?? null;
                $barcodeId = $line ? $this->labelOf($line, $variantId, $item['barcodeId'] ?? null) : ($item['barcodeId'] ?? null);
                // Goods come back at what they cost when they were sold, never at the price they were sold for.
                $cost = (float) ($line->cost_price ?? 0) ?: (float) ($variantCosts[$variantId] ?? 0) ?: (float) ($product->cost_price ?? 0);

                PosReturnItem::create([
                    'pos_return_id' => $posReturn->id,
                    'pos_sale_item_id' => $line?->id,
                    'product_id' => $item['productId'],
                    'variant_id' => $variantId,
                    'barcode_id' => $barcodeId,
                    'quantity' => $qty,
                    'refund_price' => $price,
                    'subtotal' => $paid, // Like a sale line: after discount, tax included.
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'cost_price' => $cost ?: null,
                    'discount' => $discount,
                ]);

                // A refunded service (stitching, alteration) puts nothing back on the shelf.
                if ($product?->is_service) {
                    continue;
                }
                // Locked, audited increment that also keeps available_quantity in sync.
                $this->stockService->adjust(
                    storeId: $storeId,
                    productId: (int) $item['productId'],
                    variantId: $variantId ? (int) $variantId : null,
                    delta: $qty,
                    referenceType: 'POS_RETURN',
                    referenceId: $posReturn->id,
                    costPrice: $cost,
                    userId: $request->user()?->id,
                );

                // The unit's physical label is back on the shelf and sellable again - reactivate it (no-op for
                // PACK/CUT, whose shared barcode was never deactivated on sale).
                if ($barcodeId) {
                    Barcode::where('id', $barcodeId)->update(['is_active' => true]);
                }
            }

            // The points the customer earned on the returned goods are taken back (in proportion to the refund).
            $customerId = $posReturn->customer_id ?: ($posReturn->pos_sale_id ? PosSale::whereKey($posReturn->pos_sale_id)->value('customer_id') : null);
            $customer = $customerId ? Customer::whereKey($customerId)->lockForUpdate()->first() : null;
            if ($customer && $posReturn->pos_sale_id) {
                app(LoyaltyLedger::class)->onReturn($posReturn, $customer, $request->user()?->id);
            }

            // Refunded as a credit note: a numbered note for the amount, with an expiry, that bills can use in parts.
            if ($refundMode === GiftCredit::CREDIT_NOTE && $payBack > 0) {
                app(GiftCreditService::class)->issue($request, $storeId, GiftCredit::CREDIT_NOTE, $payBack, [
                    'customer_id' => $customerId ?: null,
                    'source_pos_return_id' => $posReturn->id,
                    'source_pos_sale_id' => $posReturn->pos_sale_id,
                    'date' => $business['shifted'] ? Carbon::parse($business['date']) : null,
                ]);
            }

            return $posReturn;
        });
    }

    /**
     * The label that comes back with a bill line: the one it was sold with, whatever the screen sent. An older bill does
     * not name it; the label sent then counts only when it is of the same product and size.
     */
    private function labelOf(PosSaleItem $line, mixed $variantId, mixed $sent): ?int
    {
        if ($line->barcode_id || ! $sent) {
            return $line->barcode_id ? (int) $line->barcode_id : null;
        }

        return Barcode::whereKey($sent)->where('product_id', $line->product_id)->where('variant_id', $variantId ?: null)->value('id');
    }

    /** The refund that comes off the bill: the bill, the customer's balance and their credit ledger all go down by it. */
    private function takeOffDue(PosSale $sale, PosReturn $return, float $amount, ?int $userId): void
    {
        $sale->paid_amount = round((float) $sale->paid_amount + $amount, 2);
        if ($sale->remaining_amount <= 0) {
            $sale->status = 'SETTLED';
        }
        $sale->save();
        $customer = $sale->is_credit && $sale->customer_id ? Customer::whereKey($sale->customer_id)->lockForUpdate()->first() : null;
        if ($customer) {
            $customer->decrement('current_balance', $amount);
            CreditLedger::create(['customer_id' => $customer->id, 'reference_type' => 'POS_RETURN', 'reference_id' => $return->id,
                'debit' => 0, 'credit' => $amount, 'balance' => $customer->current_balance,
                'description' => "POS return {$return->return_no}", 'created_by' => $userId]);
        }
    }

    /**
     * The lines of a bill with what was sold on each and what has come back of it. Two sizes of one product, or the same
     * item at two prices, are separate lines.
     *
     * @return array<int, array{line: PosSaleItem, sold: array<string, float>, returned: array<string, float>}> by bill line id
     */
    public function billLines(int $saleId): array
    {
        $amounts = fn ($row) => ['quantity' => (float) $row->quantity, 'discount' => (float) $row->discount,
            'tax_amount' => (float) $row->tax_amount, 'paid' => (float) $row->subtotal];
        $lines = [];
        foreach (PosSaleItem::with(['product', 'barcode:id,barcode'])->where('pos_sale_id', $saleId)->orderBy('id')->get() as $line) {
            $lines[$line->id] = ['line' => $line, 'sold' => $amounts($line), 'returned' => self::NOTHING];
        }
        $before = PosReturnItem::whereHas('posReturn', fn ($q) => $q->where('pos_sale_id', $saleId)->where('status', '!=', 'CANCELLED'))->orderBy('id')->get();
        foreach ($before as $row) {
            $back = $amounts($row);
            // A return saved before bill lines were kept: its barcode or size tells which line it was, else any line of the product.
            $matches = $row->pos_sale_item_id && isset($lines[$row->pos_sale_item_id]) ? [$row->pos_sale_item_id]
                : ($this->matchingLines($lines, $row->product_id, $row->variant_id, $row->barcode_id)
                    ?: array_keys(array_filter($lines, fn ($entry) => $entry['line']->product_id === $row->product_id)));
            $left = $back['quantity'];
            foreach ($matches as $index => $id) {
                $room = $index === count($matches) - 1 ? $left : min($left, max(0, $lines[$id]['sold']['quantity'] - $lines[$id]['returned']['quantity']));
                if ($room <= 0 || $back['quantity'] <= 0) {
                    continue;
                }
                foreach ($back as $key => $value) {
                    $lines[$id]['returned'][$key] += $value * $room / $back['quantity'];
                }
                $left -= $room;
            }
        }

        return $lines;
    }

    /**
     * The bill lines a returned item can belong to: by its barcode, then by its size, and by the product alone only when
     * the bill does not say which size it sold.
     *
     * @return list<int>
     */
    private function matchingLines(array $lines, int $productId, ?int $variantId, ?int $barcodeId): array
    {
        $lines = array_filter($lines, fn ($entry) => (int) $entry['line']->product_id === $productId);
        foreach (['barcode_id' => $barcodeId, 'variant_id' => $variantId] as $column => $wanted) {
            $found = $wanted ? array_filter($lines, fn ($entry) => (int) $entry['line']->{$column} === $wanted) : [];
            if ($found) {
                return array_keys($found);
            }
        }

        return array_keys($variantId ? array_filter($lines, fn ($entry) => ! $entry['line']->variant_id) : $lines);
    }

    /**
     * What each line refunds. Against a bill, the quantity left on it is counted here and never taken from the screen.
     *
     * @param  list<array>  $itemsData
     * @return list<array{item: array, line: PosSaleItem|null, qty: float, price: float, tax_rate: float, discount: float, tax_amount: float, paid: float}>
     */
    private function refundLines(?PosSale $sale, array $itemsData): array
    {
        $refundLines = [];
        if (! $sale) {
            foreach ($itemsData as $item) {
                $qty = (float) ($item['qty'] ?? 1);
                $price = (float) ($item['price'] ?? 0);
                $taxRate = (float) ($item['tax'] ?? 0);
                $discount = round(max(0, (float) ($item['discount'] ?? 0)), 2);
                ['tax' => $taxAmount, 'net' => $base] = LineTax::split(max(0, round($qty * $price - $discount, 2)), $taxRate, filter_var($item['taxInclusive'] ?? false, FILTER_VALIDATE_BOOLEAN));
                $refundLines[] = ['item' => $item, 'line' => null, 'qty' => $qty, 'price' => $price, 'tax_rate' => $taxRate,
                    'discount' => $discount, 'tax_amount' => $taxAmount, 'paid' => round($base + $taxAmount, 2)];
            }

            return $refundLines;
        }

        $lines = $this->billLines($sale->id);
        foreach ($itemsData as $item) {
            $qty = (float) ($item['qty'] ?? 1);
            $productId = (int) $item['productId'];
            $lineId = (int) ($item['saleItemId'] ?? 0);
            $matches = $lineId
                ? (isset($lines[$lineId]) && (int) $lines[$lineId]['line']->product_id === $productId ? [$lineId] : [])
                : $this->matchingLines($lines, $productId, (int) ($item['variantId'] ?? 0) ?: null, (int) ($item['barcodeId'] ?? 0) ?: null);
            if (! $lineId && empty($item['variantId']) && empty($item['barcodeId']) && $this->differ($lines, $matches)) {
                throw new PosReturnNotReturnableException(($lines[$matches[0]]['line']->product?->name ?? 'This item').' is on this bill in more than one size or price. Scan the piece that is coming back, or load the bill again and pick its line.');
            }
            $left = fn (int $id) => max(0, round($lines[$id]['sold']['quantity'] - $lines[$id]['returned']['quantity'], 3));
            $remaining = array_sum(array_map($left, $matches));
            if ($qty > $remaining + 0.0001) {
                throw new PosReturnNotReturnableException("Cannot return {$qty} of this item: only {$remaining} can still be returned from this bill.");
            }
            foreach ($matches as $id) {
                $take = min($qty, $left($id));
                if ($take <= 0) {
                    continue;
                }
                $qty = round($qty - $take, 3);
                $refund = $this->refundOf($lines, $id, $take);
                foreach ($refund as $key => $value) {
                    $lines[$id]['returned'][$key] += $value; // The same line again further down this return counts against what is left now.
                }
                $line = $lines[$id]['line'];
                $refundLines[] = ['item' => $item, 'line' => $line, 'qty' => $take, 'price' => (float) $line->selling_price, 'tax_rate' => (float) $line->tax_rate,
                    'discount' => $refund['discount'], 'tax_amount' => $refund['tax_amount'], 'paid' => $refund['paid']];
            }
        }

        return $refundLines;
    }

    /** Whether these lines were sold as different sizes or at different prices per piece. */
    private function differ(array $lines, array $ids): bool
    {
        return count(array_unique(array_map(fn ($id) => $lines[$id]['line']->variant_id.'|'
            .round($lines[$id]['sold']['paid'] / max(0.001, $lines[$id]['sold']['quantity']), 2), $ids))) > 1;
    }

    /**
     * Refund what the customer actually paid: a bill line's discount and tax are shared out by quantity, so returning
     * 1 of 3 refunds a third of the discounted, taxed line.
     *
     * @return array{quantity: float, discount: float, tax_amount: float, paid: float}
     */
    private function refundOf(array $lines, int $id, float $qty): array
    {
        ['line' => $line, 'sold' => $sold, 'returned' => $before] = $lines[$id];
        $share = $qty / $sold['quantity'];
        $discount = round($sold['discount'] * $share, 2);
        $taxAmount = round($sold['tax_amount'] * $share, 2);
        if ($sold['paid'] <= 0) {
            return ['quantity' => $qty, 'discount' => $discount, 'tax_amount' => $taxAmount,
                'paid' => round($qty * (float) $line->selling_price - $discount + $taxAmount, 2)];
        }
        $paid = round($sold['paid'] * $share, 2);
        // The last pieces of a line refund whatever is left of it, so returning a bill piece by piece never
        // pays back more (or less) than the customer paid, whatever the rounding of each third came to.
        if ($qty + $before['quantity'] >= $sold['quantity'] - 0.0001) {
            $discount = round(max(0, $sold['discount'] - $before['discount']), 2);
            $taxAmount = round(max(0, $sold['tax_amount'] - $before['tax_amount']), 2);
            $paid = round(max(0, $sold['paid'] - $before['paid']), 2);
        }
        // Older returns refunded the average of two sizes, so another line may have had more than it cost:
        // together the product's lines never pay back more than they came to.
        $same = array_filter($lines, fn ($entry) => $entry['line']->product_id === $line->product_id);
        $left = round(max(0, array_sum(array_map(fn ($entry) => $entry['sold']['paid'] - $entry['returned']['paid'], $same))), 2);
        if ($paid > $left) {
            $taxAmount = round($taxAmount * $left / $paid, 2);
            $paid = $left;
        }

        return ['quantity' => $qty, 'discount' => $discount, 'tax_amount' => $taxAmount, 'paid' => $paid];
    }
}
