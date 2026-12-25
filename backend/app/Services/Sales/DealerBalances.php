<?php

namespace App\Services\Sales;

use App\Services\Documents\DocumentNumberService;
use Illuminate\Support\Facades\DB;

/**
 * What is still due on dealer invoices: grand total less what was paid on the invoice, receipts allocated to it and
 * returns made against it. Cancelled invoices, receipts and returns do not count. Money the store owes the dealer
 * (a return without an invoice, or of one that was paid) is set off against their open invoices, oldest first like
 * a receipt, so the dues here add up to the dealer's ledger. One place for the invoice list, the Dealer Receipt
 * screen and the Finance dashboard.
 */
class DealerBalances
{
    public const CANCELLED = ['CANCELLED', 'CANCELED'];

    /**
     * @param  list<int>  $invoiceIds
     * @return array<int, array{total: float, paid_now: float, received: float, returned: float, credit_used: float, balance: float, status: string}>
     */
    public function forInvoices(array $invoiceIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $invoiceIds)));
        if ($ids === []) {
            return [];
        }
        $used = [];
        foreach (DB::table('dealer_invoices')->whereIn('id', $ids)->distinct()->get(['store_id', 'customer_id'])->groupBy('store_id') as $storeId => $dealers) {
            $used += $this->setOff((int) $storeId, $dealers->pluck('customer_id')->all())['used'];
        }

        $out = [];
        foreach ($this->figures($ids) as $id => $row) {
            $row['credit_used'] = $used[$id] ?? 0.0;
            $row['balance'] = max(0.0, round(self::due($row) - $row['credit_used'], 2));
            $row['status'] = $row['balance'] < 0.01 ? 'Paid' : ($row['balance'] < $row['total'] - 0.005 ? 'Part paid' : 'Credit');
            $out[(int) $id] = $row;
        }

        return $out;
    }

    /**
     * A store's open (not cancelled, balance due) dealer invoices, oldest first, optionally for one dealer.
     *
     * @return list<array<string, mixed>>
     */
    public function open(int $storeId, ?int $customerId = null): array
    {
        $invoices = DB::table('dealer_invoices as d')->leftJoin('customers as c', 'c.id', '=', 'd.customer_id')
            ->where('d.store_id', $storeId)->whereNotIn('d.status', self::CANCELLED)
            ->when($customerId, fn ($q) => $q->where('d.customer_id', $customerId))
            ->orderBy('d.invoice_date')->orderBy('d.id')
            ->get(['d.id', 'd.invoice_no', 'd.invoice_date', 'd.customer_id', 'd.grand_total', 'c.name as customer_name', 'c.phone as customer_phone']);
        $balances = $this->forInvoices($invoices->pluck('id')->all());

        return $invoices->map(fn ($i) => [
            'id' => (int) $i->id, 'invoice_no' => $i->invoice_no, 'bill_no' => DocumentNumberService::short($i->invoice_no, 'D'),
            'invoice_date' => substr((string) $i->invoice_date, 0, 10), 'customer_id' => (int) $i->customer_id, 'customer_name' => $i->customer_name, 'customer_phone' => $i->customer_phone,
            ...$balances[(int) $i->id],
        ])->filter(fn ($i) => $i['balance'] >= 0.01)->values()->all();
    }

    /**
     * What the store still owes each dealer after every open invoice is covered.
     *
     * @return array<int, float> customer id => amount
     */
    public function unusedCredit(int $storeId): array
    {
        return array_filter($this->setOff($storeId)['left'], fn (float $amount) => $amount >= 0.01);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{total: float, paid_now: float, received: float, returned: float}>
     */
    private function figures(array $ids): array
    {
        $totals = DB::table('dealer_invoices')->whereIn('id', $ids)->pluck('grand_total', 'id');
        $paidNow = DB::table('dealer_invoice_payments')->whereIn('dealer_invoice_id', $ids)
            ->groupBy('dealer_invoice_id')->selectRaw('dealer_invoice_id, SUM(amount) as amount')->pluck('amount', 'dealer_invoice_id');
        $received = DB::table('dealer_receipt_items as i')->join('dealer_receipts as r', 'r.id', '=', 'i.dealer_receipt_id')
            ->whereIn('i.dealer_invoice_id', $ids)->whereNotIn('r.status', self::CANCELLED)
            ->groupBy('i.dealer_invoice_id')->selectRaw('i.dealer_invoice_id, SUM(i.amount) as amount')->pluck('amount', 'dealer_invoice_id');
        $returned = DB::table('dealer_invoice_returns')->whereIn('dealer_invoice_id', $ids)->whereNotIn('status', self::CANCELLED)
            ->groupBy('dealer_invoice_id')->selectRaw('dealer_invoice_id, SUM(grand_total) as amount')->pluck('amount', 'dealer_invoice_id');

        return $totals->map(fn ($total, $id) => ['total' => round((float) $total, 2), 'paid_now' => round((float) ($paidNow[$id] ?? 0), 2),
            'received' => round((float) ($received[$id] ?? 0), 2), 'returned' => round((float) ($returned[$id] ?? 0), 2)])->all();
    }

    /** Below zero when more was paid and returned than the invoice came to. */
    private static function due(array $row): float
    {
        return round($row['total'] - $row['paid_now'] - $row['received'] - $row['returned'], 2);
    }

    /**
     * The dealers' credit, given to their open invoices oldest first. Only a return, or a receipt left on a cancelled
     * invoice, can put a dealer in credit, so dealers without either are skipped.
     *
     * @param  list<int>|null  $customerIds  every dealer of the store when null
     * @return array{used: array<int, float>, left: array<int, float>} by invoice id, and by customer id
     */
    private function setOff(int $storeId, ?array $customerIds = null): array
    {
        $credit = DB::table('dealer_invoice_returns')->where('store_id', $storeId)->whereNotIn('status', self::CANCELLED)
            ->when($customerIds !== null, fn ($q) => $q->whereIn('customer_id', $customerIds))
            ->groupBy('customer_id')->selectRaw('customer_id, SUM(CASE WHEN dealer_invoice_id IS NULL THEN grand_total ELSE 0 END) as amount')
            ->pluck('amount', 'customer_id')->map(fn ($amount) => (float) $amount)->all();
        $stranded = DB::table('dealer_receipt_items as i')->join('dealer_receipts as r', 'r.id', '=', 'i.dealer_receipt_id')
            ->join('dealer_invoices as d', 'd.id', '=', 'i.dealer_invoice_id')
            ->where('r.store_id', $storeId)->whereNotIn('r.status', self::CANCELLED)->whereIn('d.status', self::CANCELLED)
            ->when($customerIds !== null, fn ($q) => $q->whereIn('r.customer_id', $customerIds))
            ->groupBy('r.customer_id')->selectRaw('r.customer_id, SUM(i.amount) as amount')->pluck('amount', 'customer_id');
        foreach ($stranded as $customerId => $amount) {
            $credit[$customerId] = ($credit[$customerId] ?? 0.0) + (float) $amount;
        }
        if ($credit === []) {
            return ['used' => [], 'left' => []];
        }

        $invoices = DB::table('dealer_invoices')->where('store_id', $storeId)->whereNotIn('status', self::CANCELLED)
            ->whereIn('customer_id', array_keys($credit))->orderBy('invoice_date')->orderBy('id')->pluck('customer_id', 'id');
        $due = array_map(self::due(...), $this->figures($invoices->keys()->all()));
        foreach ($invoices as $id => $customerId) {
            $credit[$customerId] += max(0.0, -$due[$id]);
        }
        $used = [];
        foreach ($invoices as $id => $customerId) {
            $part = round(min($credit[$customerId], max(0.0, $due[$id])), 2);
            if ($part > 0) {
                $used[$id] = $part;
                $credit[$customerId] -= $part;
            }
        }

        return ['used' => $used, 'left' => array_map(fn (float $amount) => round($amount, 2), $credit)];
    }
}
