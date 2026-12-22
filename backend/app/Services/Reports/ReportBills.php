<?php

namespace App\Services\Reports;

use App\Models\PosSale;
use App\Support\WholeList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Bills for the sales reports (GET /pos-sales?all=true&view=report). The reports read every bill the shop has made, so
 * this sends only the fields they add up or show, and reads the lines straight from the table: building each line, its
 * product and its label as a model took most of the time.
 */
class ReportBills
{
    private const COLUMNS = ['id', 'store_id', 'counter_id', 'counter_name', 'settlement_id', 'customer_id', 'user_id', 'invoice_no', 'sale_date', 'total_items', 'total_qty', 'subtotal',
        'discount_amount', 'tax_amount', 'round_off', 'grand_total', 'paid_amount', 'change_amount', 'payment_mode', 'status', 'is_credit', 'igst', 'applied_pos_return_id', 'created_at'];

    /** @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>} the bills, and the paging fields */
    public static function read(Builder $query, Request $request): array
    {
        [$sales, $whole] = WholeList::read($query->setEagerLoads([])->select(self::COLUMNS)
            ->with(['appliedReturn:id,total_refund', 'settlement:id,batch_no', 'customer:id,name,phone', 'user:id,name', 'payments:id,pos_sale_id,payment_mode,amount']), $request, ['id' => 'desc']);

        $lines = DB::table('pos_sale_items as i')->leftJoin('products as p', 'p.id', '=', 'i.product_id')->leftJoin('barcodes as b', 'b.id', '=', 'i.barcode_id')
            ->whereIn('i.pos_sale_id', $sales->modelKeys())->orderBy('i.id')
            ->get(['i.pos_sale_id', 'i.id', 'i.quantity', 'i.cost_price', 'i.selling_price', 'i.tax_rate', 'i.discount', 'i.tax_amount', 'i.subtotal', 'i.sales_man_name', 'p.name', 'p.hsn_code', 'b.barcode'])
            ->groupBy('pos_sale_id');

        return [$sales->map(fn (PosSale $sale) => [...self::bill($sale), 'items' => ($lines[$sale->id] ?? collect())->map(fn ($line) => [
            'id' => $line->id, 'quantity' => $line->quantity, 'cost_price' => $line->cost_price, 'selling_price' => $line->selling_price, 'tax_rate' => $line->tax_rate,
            'discount' => $line->discount, 'tax_amount' => $line->tax_amount, 'subtotal' => $line->subtotal, 'sales_man_name' => $line->sales_man_name,
            'product' => ['name' => $line->name, 'hsn_code' => $line->hsn_code], 'barcode' => $line->barcode === null ? null : ['barcode' => $line->barcode],
        ])->values()->all()])->all(), $whole];
    }

    /** @return array<string, mixed> what PosSale::toArray() gives for these fields, without its slow cast of every one */
    private static function bill(PosSale $sale): array
    {
        return [
            ...$sale->getAttributes(),
            'sale_date' => $sale->sale_date?->toJSON(),
            'created_at' => $sale->created_at?->toJSON(),
            'is_credit' => (bool) $sale->is_credit,
            'igst' => (bool) $sale->igst,
            'bill_no' => $sale->bill_no,
            'net_amount' => (float) $sale->grand_total,
            'remaining_amount' => $sale->remaining_amount,
            'customer_name' => $sale->customer_name,
            'settlement_no' => $sale->settlement_no,
            'user_name' => $sale->user_name,
            'customer' => $sale->customer ? ['id' => $sale->customer->id, 'name' => $sale->customer->name, 'phone' => $sale->customer->phone] : null,
            'user' => $sale->user ? ['id' => $sale->user->id, 'name' => $sale->user->name] : null,
            'payments' => $sale->payments->map(fn ($payment) => ['payment_mode' => $payment->payment_mode, 'amount' => $payment->amount])->all(),
        ];
    }
}
