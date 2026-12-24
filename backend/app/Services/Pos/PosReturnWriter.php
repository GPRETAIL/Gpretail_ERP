<?php

namespace App\Services\Pos;

use App\Exceptions\PosReturnNotReturnableException;
use App\Models\Barcode;
use App\Models\Customer;
use App\Models\GiftCredit;
use App\Models\PosReturn;
use App\Models\PosReturnItem;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Product;
use App\Services\Approvals\ApprovalService;
use App\Services\Crm\LoyaltyLedger;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockService;
use App\Services\Sales\BusinessDate;
use App\Services\Sales\GiftCreditService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes a POS return: the returnable quantity is checked against the original bill, the refund is what the customer
 * actually paid for those units, and the stock comes back. Used by POS Return and by POS Old's exchange.
 */
class PosReturnWriter
{
    public function __construct(private readonly StockService $stockService) {}

    /**
     * @param  array{standalone?: bool, sourcePosSaleId?: int|null, items: list<array>, customerId?: int|null,
     *     refundMode?: string, returnReasonId?: int|null, returnReasonName?: string|null, approvalToken?: string|null}  $input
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
            if (! $standalone && ! PosSale::whereKey($sourcePosSaleId)->lockForUpdate()->first(['id'])) {
                throw new PosReturnNotReturnableException('This bill was not found. It may be cancelled already.');
            }
            $refundLines = $this->refundLines($standalone ? null : (int) $sourcePosSaleId, $itemsData);
            $totalRefund = round(array_sum(array_column($refundLines, 6)), 2);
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
                'customer_id' => $input['customerId'] ?? null,
                'return_no' => $returnNo,
                'return_date' => app(BusinessDate::class)->stamp($business),
                'billed_at' => now(),
                'total_refund' => $totalRefund,
                'refund_mode' => $input['refundMode'] ?? 'CASH',
                'status' => 'COMPLETED',
                'created_by' => $request->user()->id ?? 1,
                'return_reason_id' => $input['returnReasonId'] ?? null,
                'return_reason_name' => $input['returnReasonName'] ?? null,
                'standalone' => $standalone,
            ]);
            $approval?->forceFill(['status' => 'used', 'used_at' => now(), 'pos_return_id' => $posReturn->id])->save();

            $services = Product::whereIn('id', array_map(fn ($line) => (int) $line[0]['productId'], $refundLines))
                ->where('is_service', true)->pluck('id')->flip();
            foreach ($refundLines as [$item, $qty, $price, $taxRate, $discount, $taxAmount, $paid]) {
                $barcodeId = isset($item['barcodeId']) ? (int) $item['barcodeId'] : null;

                PosReturnItem::create([
                    'pos_return_id' => $posReturn->id,
                    'product_id' => $item['productId'],
                    'variant_id' => $item['variantId'] ?? null,
                    'barcode_id' => $barcodeId,
                    'quantity' => $qty,
                    'refund_price' => $price,
                    'subtotal' => $paid, // Like a sale line: after discount, tax included.
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'cost_price' => $item['cost'] ?? null,
                    'discount' => $discount,
                ]);

                // A refunded service (stitching, alteration) puts nothing back on the shelf.
                if ($services->has((int) $item['productId'])) {
                    continue;
                }
                // Locked, audited increment that also keeps available_quantity in sync.
                $this->stockService->adjust(
                    storeId: $storeId,
                    productId: (int) $item['productId'],
                    variantId: isset($item['variantId']) ? (int) $item['variantId'] : null,
                    delta: $qty,
                    referenceType: 'POS_RETURN',
                    referenceId: $posReturn->id,
                    costPrice: $price,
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
            if (strtoupper((string) ($input['refundMode'] ?? '')) === GiftCredit::CREDIT_NOTE && $totalRefund > 0) {
                app(GiftCreditService::class)->issue($request, $storeId, GiftCredit::CREDIT_NOTE, $totalRefund, [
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
     * What each line refunds. Against a bill, the quantity left on it is counted here and never taken from the screen.
     *
     * @param  list<array>  $itemsData
     * @return list<array{0: array, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> item, quantity, price, tax rate, discount, tax, refund
     */
    private function refundLines(?int $sourcePosSaleId, array $itemsData): array
    {
        // A product can sit on several lines of one bill; return against their combined totals.
        $sold = $sourcePosSaleId === null ? collect() : PosSaleItem::where('pos_sale_id', $sourcePosSaleId)->get()->groupBy('product_id')
            ->map(fn ($lines) => [
                'quantity' => (float) $lines->sum('quantity'),
                'price' => (float) $lines->first()->selling_price,
                'tax_rate' => (float) $lines->first()->tax_rate,
                'discount' => (float) $lines->sum('discount'),
                'tax_amount' => (float) $lines->sum('tax_amount'),
                'paid' => (float) $lines->sum('subtotal'),
            ]);
        $returned = $sourcePosSaleId === null ? [] : PosReturnItem::whereHas('posReturn', fn ($q) => $q->where('pos_sale_id', $sourcePosSaleId))
            ->get()->groupBy('product_id')->map(fn ($lines) => [
                'quantity' => (float) $lines->sum('quantity'),
                'discount' => (float) $lines->sum('discount'),
                'tax_amount' => (float) $lines->sum('tax_amount'),
                'paid' => (float) $lines->sum('subtotal'),
            ])->all();

        $refundLines = [];
        foreach ($itemsData as $item) {
            $qty = (float) ($item['qty'] ?? 1);
            $line = $sold->get($item['productId']);
            if ($sourcePosSaleId !== null) {
                $before = $returned[$item['productId']] ?? ['quantity' => 0.0, 'discount' => 0.0, 'tax_amount' => 0.0, 'paid' => 0.0];
                $remaining = max(0, ($line['quantity'] ?? 0) - $before['quantity']);
                if ($qty > $remaining + 0.0001) {
                    throw new PosReturnNotReturnableException("Cannot return {$qty} of this item: only {$remaining} remains returnable from this bill.");
                }
                if ($line && $line['quantity'] > 0) {
                    // Refund what the customer actually paid: a bill line's discount and tax are shared out by quantity,
                    // so returning 1 of 3 refunds a third of the discounted, taxed line.
                    $share = $qty / $line['quantity'];
                    $discount = round($line['discount'] * $share, 2);
                    $taxAmount = round($line['tax_amount'] * $share, 2);
                    $paid = $line['paid'] > 0
                        ? round($line['paid'] * $share, 2)
                        : round($qty * $line['price'] - $discount + $taxAmount, 2);
                    // The last pieces of a line refund whatever is left of it, so returning a bill piece by piece never
                    // pays back more (or less) than the customer paid, whatever the rounding of each third came to.
                    if ($line['paid'] > 0 && $qty + $before['quantity'] >= $line['quantity'] - 0.0001) {
                        $discount = round(max(0, $line['discount'] - $before['discount']), 2);
                        $taxAmount = round(max(0, $line['tax_amount'] - $before['tax_amount']), 2);
                        $paid = round(max(0, $line['paid'] - $before['paid']), 2);
                    }
                    // The same product again further down this return counts against what is left now.
                    $returned[$item['productId']] = ['quantity' => $before['quantity'] + $qty, 'discount' => $before['discount'] + $discount,
                        'tax_amount' => $before['tax_amount'] + $taxAmount, 'paid' => $before['paid'] + $paid];
                    $refundLines[] = [$item, $qty, $line['price'], $line['tax_rate'], $discount, $taxAmount, $paid];

                    continue;
                }
            }
            $price = (float) ($item['price'] ?? 0);
            $taxRate = (float) ($item['tax'] ?? 0);
            $discount = round(max(0, (float) ($item['discount'] ?? 0)), 2);
            $base = max(0, $qty * $price - $discount);
            $taxAmount = round($base * $taxRate / 100, 2);
            $refundLines[] = [$item, $qty, $price, $taxRate, $discount, $taxAmount, round($base + $taxAmount, 2)];
        }

        return $refundLines;
    }
}
