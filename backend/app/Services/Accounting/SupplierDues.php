<?php

namespace App\Services\Accounting;

use App\Services\Tenancy\StoreQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a store still owes its suppliers, bill by bill: purchase invoices, direct purchases and opening bills, less what
 * was paid and what was sent back. The supplier's ledger account counts a purchase return at once, so the dues do too;
 * otherwise the shop pays for goods it returned. A return comes off the invoice it was made from, then off the
 * supplier's oldest bills, and so does money paid for a purchase that no longer exists. Only the caller's stores are read (StoreQuery).
 */
class SupplierDues
{
    /** A bill without a due date or credit days is overdue after this many days. */
    public const OVERDUE_DAYS = 30;

    /**
     * Open bills, newest first: type, id, no (ours), bill_no (the supplier's), supplier, date, bill_date, due_date, total,
     * paid, returned, balance, city (the supplier's, a city id or name). $dueBy keeps those due by that day, and those without a due date dated by $datedBy.
     */
    public function open(?int $storeId = null, ?int $supplierId = null, string $search = '', ?string $dueBy = null, ?string $datedBy = null): Collection
    {
        $returned = $this->returned($storeId, $supplierId);

        return collect(['invoice', 'direct', 'opening'])->flatMap(fn (string $type) => $this->bills($type, $storeId)
            ->when($supplierId, fn ($q) => $q->where('b.supplier_id', $supplierId))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('b.no', 'like', "%{$search}%")->orWhere('b.supplier_name', 'like', "%{$search}%")))
            ->when($dueBy, fn ($q) => $q->where(fn ($w) => $w->where('b.due_date', '<=', $dueBy.' 23:59:59')
                ->orWhere(fn ($none) => $none->whereNull('b.due_date')->where(fn ($d) => $d->whereNotNull('b.credit_days')->orWhere('b.bill_date', '<=', $datedBy.' 23:59:59')))))
            ->get()->map(function (object $bill) use ($type, $returned) {
                $bill->type = $type;
                $bill->date = $bill->date ? substr((string) $bill->date, 0, 10) : null;
                $bill->bill_date = $bill->bill_date ? substr((string) $bill->bill_date, 0, 10) : null;
                $bill->due_date = self::dueDate($bill->due_date, $bill->credit_days, $bill->bill_date);
                $bill->returned = $returned["$type:{$bill->id}"] ?? 0.0;
                $bill->balance = round((float) $bill->total - (float) $bill->paid - $bill->returned, 2);

                return $bill;
            }))->filter(fn (object $bill) => $bill->balance > 0)
            ->sortBy([['date', 'desc'], ['id', 'desc']])->values();
    }

    /**
     * How much of each open bill is settled by goods sent back, as ['direct:12' => 500.0]. Without open bills to take it
     * from, a return is money the supplier owes and waits for the next bill.
     *
     * @return array<string, float>
     */
    public function returned(?int $storeId = null, ?int $supplierId = null): array
    {
        $returns = StoreQuery::table('purchase_returns as r')->whereNotNull('r.supplier_id')
            ->where(fn ($q) => $q->whereNull('r.status')->orWhereNotIn('r.status', LedgerPoster::CLOSED))
            ->when($storeId, fn ($q) => $q->where('r.store_id', $storeId))->when($supplierId, fn ($q) => $q->where('r.supplier_id', $supplierId))
            ->get(['r.id', 'r.store_id', 'r.supplier_id', 'r.purchase_invoice_id', 'r.total_amount', 'r.tax_amount']);
        $stranded = $this->stranded($storeId, $supplierId);
        if ($returns->isEmpty() && $stranded->isEmpty()) {
            return [];
        }
        // As LedgerPoster books it: a return from before tax_amount was kept has its GST on the lines, on top of the total.
        $lineTax = DB::table('purchase_return_items')->groupBy('purchase_return_id')
            ->whereIn('purchase_return_id', $returns->whereNull('tax_amount')->pluck('id'))->selectRaw('purchase_return_id, SUM(tax_amount) as tax')->pluck('tax', 'purchase_return_id');
        $suppliers = $returns->concat($stranded)->pluck('supplier_id')->unique()->values();
        $bills = collect(['invoice', 'direct', 'opening'])->flatMap(fn (string $type) => $this->bills($type, $storeId)->whereIn('b.supplier_id', $suppliers)->get()
            ->map(fn (object $bill) => ['key' => "$type:{$bill->id}", 'owner' => "{$bill->store_id}:{$bill->supplier_id}", 'date' => (string) $bill->date, 'id' => $bill->id,
                'left' => round((float) $bill->total - (float) $bill->paid, 2)]))
            ->sortBy([['date', 'asc'], ['id', 'asc']])->groupBy('owner')->map(fn (Collection $own) => $own->keyBy('key')->all())->all();

        $out = [];
        $take = function (string $owner, string $key, float $credit) use (&$bills, &$out): float {
            $part = min($credit, $bills[$owner][$key]['left'] ?? 0);
            if ($part > 0) {
                $bills[$owner][$key]['left'] -= $part;
                $out[$key] = round(($out[$key] ?? 0) + $part, 2);
            }

            return round($credit - max(0, $part), 2);
        };
        $credits = [];
        foreach ($returns as $return) {
            $owner = "{$return->store_id}:{$return->supplier_id}";
            $credit = round((float) $return->total_amount + ($return->tax_amount === null ? (float) ($lineTax[$return->id] ?? 0) : 0), 2);
            $credits[$owner] = ($credits[$owner] ?? 0) + ($return->purchase_invoice_id ? $take($owner, "invoice:{$return->purchase_invoice_id}", $credit) : $credit);
        }
        foreach ($stranded as $payment) {
            $owner = "{$payment->store_id}:{$payment->supplier_id}";
            $credits[$owner] = round(($credits[$owner] ?? 0) + (float) $payment->amount, 2);
        }
        foreach ($credits as $owner => $credit) {
            foreach (array_keys($bills[$owner] ?? []) as $key) {
                if ($credit <= 0) {
                    break;
                }
                $credit = $take($owner, $key, $credit);
            }
        }

        return $out;
    }

    /** Money paid for a purchase that was deleted or cancelled afterwards. The supplier still has it, so it pays the next bills. */
    private function stranded(?int $storeId, ?int $supplierId): Collection
    {
        $gone = fn (string $table, string $column) => fn ($q) => $q->whereNotNull("i.$column")->whereNotExists(fn ($bill) => $bill->from("$table as h")
            ->whereColumn('h.id', "i.$column")->where(fn ($s) => $s->whereNull('h.status')->orWhereNotIn('h.status', LedgerPoster::CLOSED)));

        return StoreQuery::table('supplier_payments as p')->join('supplier_payment_items as i', 'i.supplier_payment_id', '=', 'p.id')->whereNotNull('p.supplier_id')
            ->when($storeId, fn ($q) => $q->where('p.store_id', $storeId))->when($supplierId, fn ($q) => $q->where('p.supplier_id', $supplierId))
            ->where(fn ($q) => $q->where($gone('purchase_invoices', 'purchase_invoice_id'))->orWhere($gone('direct_purchases', 'direct_purchase_id')))
            ->groupBy('p.store_id', 'p.supplier_id')->get(['p.store_id', 'p.supplier_id', DB::raw('SUM(i.amount_paid) as amount')]);
    }

    /** The day a bill has to be paid: the one saved on it, else its credit days after the bill date; null when neither is known. */
    public static function dueDate(?string $saved, int|string|null $creditDays, ?string $billDate): ?string
    {
        return match (true) {
            (bool) $saved => substr($saved, 0, 10),
            $billDate && $creditDays !== null => Carbon::parse($billDate)->addDays((int) $creditDays)->toDateString(),
            default => null,
        };
    }

    /** Past its due date; a bill without one, when it is older than OVERDUE_DAYS. */
    public static function overdue(?string $dueDate, ?string $billDate): bool
    {
        $due = $dueDate ?? ($billDate ? Carbon::parse($billDate)->addDays(self::OVERDUE_DAYS)->toDateString() : null);

        return $due !== null && $due < now(config('app.business_timezone'))->toDateString();
    }

    /** One kind of bill in a common shape, as `b`: those not fully paid, without cancelled bills and drafts. */
    private function bills(string $type, ?int $storeId): Builder
    {
        $status = fn ($q) => $q->whereNull('h.status')->orWhereNotIn('h.status', LedgerPoster::CLOSED);
        $query = match ($type) {
            'invoice' => StoreQuery::table('purchase_invoices as h')->leftJoin('suppliers as s', 's.id', '=', 'h.supplier_id')
                ->where('h.payment_status', '!=', 'PAID')->whereColumn('h.grand_total', '>', 'h.paid_amount')->where($status)
                ->selectRaw('h.id, h.store_id, h.supplier_id, s.name as supplier_name, s.city, h.invoice_no as no, h.invoice_no as bill_no, h.invoice_date as date, h.invoice_date as bill_date, NULL as due_date, NULL as credit_days,
                    h.grand_total as total, h.paid_amount as paid, h.discount_amount as discount'),
            'direct' => LedgerPoster::withoutDrafts(StoreQuery::table('direct_purchases as h'), 'h')->leftJoin('suppliers as s', 's.id', '=', 'h.supplier_id')
                ->where('h.payment_status', '!=', 'PAID')->whereColumn('h.total_amount', '>', 'h.paid_amount')->where($status)
                ->selectRaw('h.id, h.store_id, h.supplier_id, COALESCE(s.name, h.supplier_name) as supplier_name, s.city, h.purchase_no as no, COALESCE(NULLIF(h.invoice_no, \'\'), h.purchase_no) as bill_no,
                    h.purchase_date as date, COALESCE(h.invoice_date, h.purchase_date) as bill_date, h.due_date, h.credit_days,
                    h.total_amount as total, h.paid_amount as paid, h.discount_amount as discount'),
            default => StoreQuery::table('opening_bills as h')->leftJoin('suppliers as s', 's.id', '=', 'h.party_id')
                ->where('h.party_type', 'supplier')->whereColumn('h.amount', '>', 'h.paid_amount')
                ->selectRaw('h.id, h.store_id, h.party_id as supplier_id, s.name as supplier_name, s.city, h.bill_no as no, h.bill_no, h.bill_date as date, h.bill_date, h.due_date, NULL as credit_days,
                    h.amount as total, h.paid_amount as paid, 0 as discount'),
        };

        return DB::query()->fromSub($query->when($storeId, fn ($q) => $q->where('h.store_id', $storeId)), 'b');
    }
}
