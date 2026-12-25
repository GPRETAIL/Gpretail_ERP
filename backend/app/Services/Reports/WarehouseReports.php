<?php

namespace App\Services\Reports;

use App\Enums\PurchaseOrderStatus;
use App\Enums\TransferStatus;
use App\Models\PosSale;
use App\Support\BusinessDay;
use App\Support\WholeList;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Warehouse Reports tabs that need their own rows: purchase orders against what was received, purchase tax,
 * section-wise purchases and returns, transfers between stores and the retail stock cover. Every query keeps to the
 * stores in the request's store context (a transfer belongs to both its sending and its receiving store).
 */
class WarehouseReports
{
    public const REPORTS = ['po_lines', 'po_summary', 'purchase_tax', 'purchase_tax_summary', 'section_purchase', 'section_returns',
        'cancelled_returns', 'outwards', 'outward_lines', 'stock_movement', 'pending_inward', 'pending_outward', 'retail_stock'];

    /** Tabs of Warehouse Reports only, not offered in the Scheduler. */
    public const PAGE_REPORTS = ['stock_transactions'];

    /** @param list<int> $storeIds */
    public function rows(string $report, array $storeIds): Collection
    {
        $storeIds = $storeIds ?: [0];

        return match ($report) {
            'po_lines' => $this->poLines($storeIds),
            'po_summary' => $this->poSummary($storeIds),
            'purchase_tax' => $this->purchaseTax($storeIds),
            'purchase_tax_summary' => $this->purchaseTaxSummary($storeIds),
            'section_purchase' => $this->sectionPurchase($storeIds),
            'section_returns' => $this->sectionReturns($storeIds),
            'cancelled_returns' => CancelledDocuments::purchaseReturns($storeIds),
            'outwards' => $this->outwards($storeIds),
            'outward_lines' => $this->outwardLines($storeIds),
            'stock_movement' => $this->stockMovement($storeIds),
            'pending_inward' => $this->outwards($storeIds, TransferStatus::InTransit->value, 'h.target_store_id'),
            'pending_outward' => $this->outwards($storeIds, TransferStatus::InTransit->value, 'h.source_store_id'),
            'retail_stock' => $this->retailStock($storeIds),
            'stock_transactions' => $this->stockTransactions($storeIds),
        };
    }

    /** Every purchase order line with what has arrived (Direct Purchases received against it) and what is pending. */
    private function poLines(array $storeIds): Collection
    {
        $receipts = DB::table('direct_purchases')->whereIn('store_id', $storeIds)->whereNotNull('purchase_order_id')
            ->select('purchase_order_id', 'purchase_no', 'invoice_no')->get()->groupBy('purchase_order_id');

        return DB::table('purchase_orders as h')->whereIn('h.store_id', $storeIds)
            ->join('purchase_order_items as i', 'i.purchase_order_id', '=', 'h.id')
            ->leftJoin('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->leftJoin('sizes as z', 'z.id', '=', 'v.size_id')
            ->select('h.id as order_id', 'h.po_no', 'h.po_date', 'h.expected_date', 'h.status', 's.name as supplier', 'p.name as product', 'p.code',
                'z.name as size', 'i.quantity', 'i.received_qty', 'i.unit_cost', 'i.amount')
            ->orderByDesc('h.po_date')->orderBy('h.po_no')->pipe(fn ($q) => WholeList::capped($q, 20000))
            ->map(function ($row) use ($receipts) {
                $open = in_array($row->status, PurchaseOrderStatus::openValues(), true);
                $pending = $open ? max(0, (float) $row->quantity - (float) $row->received_qty) : 0;

                return [
                    'po_no' => $row->po_no, 'po_date' => substr((string) $row->po_date, 0, 10), 'expected_date' => $row->expected_date ? substr((string) $row->expected_date, 0, 10) : '-',
                    'status' => $this->poStatus($row->status, (float) $row->received_qty), 'supplier' => $row->supplier ?? '-', 'product' => $row->product ?? '-', 'code' => $row->code ?? '-',
                    'size' => $row->size ?? '-', 'ordered' => (float) $row->quantity, 'received' => (float) $row->received_qty, 'pending' => $pending,
                    'unit_cost' => (float) $row->unit_cost, 'amount' => (float) $row->amount, 'pending_value' => round($pending * (float) $row->unit_cost, 2),
                    'receipts' => ($receipts[$row->order_id] ?? collect())->map(fn ($r) => $r->purchase_no.($r->invoice_no ? " ({$r->invoice_no})" : ''))->implode(', ') ?: '-',
                ];
            });
    }

    private function poSummary(array $storeIds): Collection
    {
        return $this->poLines($storeIds)->groupBy('po_no')->map(fn (Collection $lines) => [
            'po_no' => $lines->first()['po_no'], 'po_date' => $lines->first()['po_date'], 'expected_date' => $lines->first()['expected_date'],
            'supplier' => $lines->first()['supplier'], 'status' => $lines->first()['status'], 'lines' => $lines->count(),
            'ordered' => $lines->sum('ordered'), 'received' => $lines->sum('received'), 'pending' => $lines->sum('pending'),
            'amount' => round($lines->sum('amount'), 2), 'receipts' => $lines->first()['receipts'],
        ])->values();
    }

    private function poStatus(string $status, float $received): string
    {
        return match (true) {
            $status === 'APPROVED' && $received > 0 => 'Part received',
            default => ucfirst(strtolower($status)),
        };
    }

    private function purchaseTax(array $storeIds): Collection
    {
        return $this->purchaseTaxLines($storeIds)->map(fn (array $row) => Arr::except($row, 'document'));
    }

    /**
     * Tax per bill and rate: a direct purchase's tax lines, and a purchase invoice's lines by their tax. `document` tells
     * bills apart, as two suppliers can use the same bill number.
     */
    private function purchaseTaxLines(array $storeIds): Collection
    {
        $direct = DB::table('direct_purchases as h')->whereIn('h.store_id', $storeIds)
            ->where(fn ($q) => $q->whereNull('h.invoice_workflow_status')->orWhere('h.invoice_workflow_status', '<>', 'temporary'))
            ->leftJoin('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->select('h.id', 'h.purchase_no', 'h.invoice_no', 'h.purchase_date', 'h.tax_lines', 'h.bill_value', 'h.tax_amount', 's.name as supplier', 'h.supplier_name')
            ->orderByDesc('h.purchase_date')->pipe(fn ($q) => WholeList::capped($q, 10000));
        // Bills typed in without tax rows are reported by their lines' purchase tax.
        $lineTaxes = DB::table('direct_purchase_items as i')->whereIn('i.direct_purchase_id', $direct->pluck('id'))
            ->leftJoin('taxes as t', 't.id', '=', 'i.tax_id')
            ->groupBy('i.direct_purchase_id', 'i.tax_id')
            ->selectRaw('i.direct_purchase_id, MAX(t.name) as tax_name, MAX(COALESCE(t.rate, 0)) as rate,
                SUM(COALESCE(i.cost, i.cost_price, 0) * COALESCE(i.qty, i.quantity, 0) - COALESCE(i.discount, 0)) as taxable, SUM(i.tax_amount) as tax')
            ->get()->groupBy('direct_purchase_id');
        $direct = $direct
            ->flatMap(function ($row) use ($lineTaxes) {
                $lines = json_decode($row->tax_lines ?? '[]', true) ?: [];
                $base = ['document' => "direct-{$row->id}", 'source' => 'Direct purchase', 'bill_no' => $row->invoice_no ?: $row->purchase_no, 'date' => substr((string) $row->purchase_date, 0, 10),
                    'supplier' => $row->supplier ?? $row->supplier_name ?? '-'];
                if (! $lines && $lineTaxes->has($row->id)) {
                    return $lineTaxes->get($row->id)->map(fn ($tax) => [...$base, 'tax_name' => $tax->tax_name ?? '-', 'rate' => (float) $tax->rate,
                        'taxable' => round((float) $tax->taxable, 2), 'tax' => round((float) $tax->tax, 2)])->all();
                }
                if (! $lines) {
                    return [[...$base, 'tax_name' => '-', 'rate' => 0.0, 'taxable' => (float) $row->bill_value, 'tax' => (float) $row->tax_amount]];
                }

                return collect($lines)->map(fn ($line) => [...$base, 'tax_name' => $line['taxTypeName'] ?? $line['tax_type_name'] ?? '-',
                    'rate' => (float) ($line['taxPerc'] ?? $line['tax_perc'] ?? 0), 'taxable' => (float) ($line['taxValue'] ?? $line['tax_value'] ?? 0),
                    'tax' => (float) ($line['taxAmount'] ?? $line['tax_amount'] ?? 0)])->all();
            });
        $invoices = DB::table('purchase_invoices as h')->whereIn('h.store_id', $storeIds)
            ->where(fn ($q) => $q->whereNull('h.status')->orWhere('h.status', '<>', 'CANCELLED'))
            ->join('purchase_invoice_items as i', 'i.purchase_invoice_id', '=', 'h.id')
            ->leftJoin('taxes as t', 't.id', '=', 'i.tax_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->groupBy('h.id', 'i.tax_id')
            ->selectRaw('h.id, MAX(h.invoice_no) as bill_no, MAX(h.invoice_date) as bill_date, MAX(s.name) as supplier, MAX(t.name) as tax_name, MAX(COALESCE(t.rate, 0)) as rate,
                SUM(i.total - i.tax_amount) as taxable, SUM(i.tax_amount) as tax')
            ->pipe(fn ($q) => WholeList::capped($q, 20000))
            ->map(fn ($row) => ['document' => "invoice-{$row->id}", 'source' => 'Purchase invoice', 'bill_no' => $row->bill_no, 'date' => substr((string) $row->bill_date, 0, 10), 'supplier' => $row->supplier ?? '-',
                'tax_name' => $row->tax_name ?? '-', 'rate' => (float) $row->rate, 'taxable' => round((float) $row->taxable, 2), 'tax' => round((float) $row->tax, 2)]);

        return $direct->concat($invoices)->concat($this->formInvoiceTax($storeIds))->sortByDesc('date')->values();
    }

    /** Invoice Entry keeps a bill's amounts by tax in its details, not as product lines. One that has product lines is counted by those. */
    private function formInvoiceTax(array $storeIds): Collection
    {
        $invoices = DB::table('purchase_invoices as h')->whereIn('h.store_id', $storeIds)
            ->where(fn ($q) => $q->whereNull('h.status')->orWhere('h.status', '<>', 'CANCELLED'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('purchase_invoice_items as i')->whereColumn('i.purchase_invoice_id', 'h.id'))
            ->leftJoin('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->select('h.id', 'h.invoice_no', 'h.invoice_date', 'h.subtotal', 'h.discount_amount', 'h.tax_amount', 'h.master_details', 's.name as supplier')
            ->orderByDesc('h.invoice_date')->pipe(fn ($q) => WholeList::capped($q, 10000))
            ->map(function ($row) {
                $row->lines = collect(json_decode($row->master_details ?? '[]', true)['warehouse_items'] ?? []);

                return $row;
            });
        $names = DB::table('taxes')->whereIn('id', $invoices->flatMap(fn ($row) => $row->lines->pluck('tax_id'))->filter()->unique())->pluck('name', 'id');

        return $invoices->flatMap(function ($row) use ($names) {
            $base = ['document' => "invoice-{$row->id}", 'source' => 'Purchase invoice', 'bill_no' => $row->invoice_no, 'date' => substr((string) $row->invoice_date, 0, 10),
                'supplier' => $row->supplier ?? '-'];
            if ($row->lines->isEmpty()) {
                return [[...$base, 'tax_name' => '-', 'rate' => 0.0, 'taxable' => round((float) $row->subtotal - (float) $row->discount_amount, 2), 'tax' => (float) $row->tax_amount]];
            }

            return $row->lines->groupBy(fn ($line) => ($line['tax_id'] ?? '').'|'.(float) ($line['tax_perc'] ?? 0))->map(function (Collection $lines) use ($base, $names) {
                $taxable = $lines->sum(fn ($line) => (float) ($line['amount_on'] ?? 0) - (float) ($line['discount'] ?? 0));

                return [...$base, 'tax_name' => $names[$lines->first()['tax_id'] ?? 0] ?? '-', 'rate' => (float) ($lines->first()['tax_perc'] ?? 0),
                    'taxable' => round($taxable, 2), 'tax' => round($lines->sum(fn ($line) => (float) ($line['net_amount'] ?? 0)) - $taxable, 2)];
            })->values()->all();
        });
    }

    private function purchaseTaxSummary(array $storeIds): Collection
    {
        return $this->purchaseTaxLines($storeIds)->groupBy(fn ($row) => number_format($row['rate'], 2))->map(fn (Collection $rows, $rate) => [
            'rate' => (float) $rate, 'bills' => $rows->pluck('document')->unique()->count(),
            'taxable' => round($rows->sum('taxable'), 2), 'tax' => round($rows->sum('tax'), 2), 'total' => round($rows->sum('taxable') + $rows->sum('tax'), 2),
        ])->sortBy('rate')->values();
    }

    /** Labels printed per section (product category) and item, with the purchase they came from. */
    private function sectionPurchase(array $storeIds): Collection
    {
        return DB::table('barcodes as b')
            ->join('products as p', 'p.id', '=', 'b.product_id')
            ->whereIn('p.company_id', $storeIds)
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('direct_purchases as d', 'd.id', '=', 'b.direct_purchase_id')
            ->leftJoin('inventory_entries as e', 'e.id', '=', 'b.inventory_entry_id')
            ->groupBy('p.category_id', 'b.product_id')
            ->selectRaw('MAX(c.name) as section, MAX(p.name) as product, MAX(p.code) as code, COUNT(*) as barcodes,
                SUM(CASE WHEN b.direct_purchase_id IS NOT NULL THEN 1 ELSE 0 END) as from_purchase, SUM(CASE WHEN b.inventory_entry_id IS NOT NULL THEN 1 ELSE 0 END) as from_entry,
                MAX(COALESCE(b.final_price, b.selling_price, 0)) as price, MAX(COALESCE(d.purchase_date, e.entry_date)) as last_received')
            ->orderBy('section')->orderBy('product')->pipe(fn ($q) => WholeList::capped($q, 20000))
            ->map(fn ($row) => ['section' => $row->section ?? '(No section)', 'product' => $row->product, 'code' => $row->code, 'barcodes' => (int) $row->barcodes,
                'from_purchase' => (int) $row->from_purchase, 'from_entry' => (int) $row->from_entry, 'price' => (float) $row->price,
                'last_received' => $row->last_received ? substr((string) $row->last_received, 0, 10) : '-']);
    }

    private function sectionReturns(array $storeIds): Collection
    {
        return DB::table('purchase_returns as h')->whereIn('h.store_id', $storeIds)
            ->join('purchase_return_items as i', 'i.purchase_return_id', '=', 'h.id')
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->groupBy('p.category_id')
            ->selectRaw('MAX(c.name) as section, COUNT(DISTINCT h.id) as returns, COUNT(DISTINCT i.product_id) as items, SUM(i.quantity) as qty, SUM(i.total) as amount')
            ->orderByDesc('amount')->get()
            ->map(fn ($row) => ['section' => $row->section ?? '(No section)', 'returns' => (int) $row->returns, 'items' => (int) $row->items,
                'qty' => (float) $row->qty, 'amount' => round((float) $row->amount, 2)]);
    }

    /** Transfers this store sent or received (optionally only those in a status, at one end). */
    private function outwards(array $storeIds, ?string $status = null, ?string $end = null): Collection
    {
        return DB::table('stock_outwards as h')
            ->where(fn ($q) => $end ? $q->whereIn($end, $storeIds) : $q->whereIn('h.source_store_id', $storeIds)->orWhereIn('h.target_store_id', $storeIds))
            ->when($status, fn ($q) => $q->where('h.status', $status))
            ->leftJoin('stores as fs', 'fs.id', '=', 'h.source_store_id')
            ->leftJoin('stores as ts', 'ts.id', '=', 'h.target_store_id')
            ->leftJoin('stock_outward_items as i', 'i.stock_outward_id', '=', 'h.id')
            ->groupBy('h.id')
            ->selectRaw('MAX(h.outward_no) as outward_no, MAX(h.outward_date) as outward_date, MAX(h.status) as status, MAX(fs.name) as from_store, MAX(ts.name) as to_store,
                MAX(h.dispatched_at) as dispatched_at, MAX(h.received_at) as received_at, COUNT(i.id) as line_count, SUM(COALESCE(i.quantity, 0)) as qty,
                SUM(COALESCE(i.received_qty, 0)) as received, SUM(COALESCE(i.quantity, 0) * COALESCE(i.unit_price, 0)) as value')
            ->orderByDesc('outward_date')->pipe(fn ($q) => WholeList::capped($q, 10000))
            ->map(fn ($row) => ['outward_no' => $row->outward_no, 'outward_date' => substr((string) $row->outward_date, 0, 10), 'from_store' => $row->from_store ?? '-',
                'to_store' => $row->to_store ?? '-', 'status' => $this->transferStatus($row->status), 'lines' => (int) $row->line_count, 'qty' => (float) $row->qty,
                'received' => (float) $row->received, 'value' => round((float) $row->value, 2),
                'dispatched_at' => $row->dispatched_at ? self::time($row->dispatched_at) : '-', 'received_at' => $row->received_at ? self::time($row->received_at) : '-']);
    }

    private function outwardLines(array $storeIds): Collection
    {
        return DB::table('stock_outwards as h')
            ->where(fn ($q) => $q->whereIn('h.source_store_id', $storeIds)->orWhereIn('h.target_store_id', $storeIds))
            ->join('stock_outward_items as i', 'i.stock_outward_id', '=', 'h.id')
            ->leftJoin('stores as fs', 'fs.id', '=', 'h.source_store_id')
            ->leftJoin('stores as ts', 'ts.id', '=', 'h.target_store_id')
            ->select('h.outward_no', 'h.outward_date', 'h.status', 'fs.name as from_store', 'ts.name as to_store', 'i.product_name', 'i.product_code', 'i.size',
                'i.design_no', 'i.quantity', 'i.received_qty', 'i.damaged_qty', 'i.unit_price')
            ->orderByDesc('h.outward_date')->pipe(fn ($q) => WholeList::capped($q, 20000))
            ->map(fn ($row) => ['outward_no' => $row->outward_no, 'outward_date' => substr((string) $row->outward_date, 0, 10), 'from_store' => $row->from_store ?? '-',
                'to_store' => $row->to_store ?? '-', 'status' => $this->transferStatus($row->status), 'product' => $row->product_name ?? '-', 'code' => $row->product_code ?? '-',
                'size' => $row->size ?: '-', 'design_no' => $row->design_no ?: '-', 'qty' => (float) $row->quantity, 'received' => (float) $row->received_qty,
                'damaged' => (float) $row->damaged_qty, 'unit_price' => (float) $row->unit_price, 'value' => round((float) $row->quantity * (float) $row->unit_price, 2)]);
    }

    /** Goods moved between each pair of stores, per item. */
    private function stockMovement(array $storeIds): Collection
    {
        return $this->outwardLines($storeIds)->where('status', '!=', 'Cancelled')->groupBy(fn ($row) => $row['from_store'].'|'.$row['to_store'].'|'.$row['code'])
            ->map(fn (Collection $rows) => ['from_store' => $rows->first()['from_store'], 'to_store' => $rows->first()['to_store'], 'product' => $rows->first()['product'],
                'code' => $rows->first()['code'], 'transfers' => $rows->pluck('outward_no')->unique()->count(), 'sent' => $rows->sum('qty'), 'received' => $rows->sum('received'),
                'in_transit' => $rows->where('status', 'In transit')->sum('qty'), 'value' => round($rows->sum('value'), 2)])
            ->sortBy([['from_store', 'asc'], ['to_store', 'asc'], ['product', 'asc']])->values();
    }

    private function transferStatus(?string $status): string
    {
        return match ($status) {
            TransferStatus::InTransit->value => 'In transit', TransferStatus::Received->value => 'Received', TransferStatus::Cancelled->value => 'Cancelled', default => (string) $status,
        };
    }

    /** Stock on hand per item against the last 30 days' sales: how many days the shelf stock lasts at that rate. */
    private function retailStock(array $storeIds): Collection
    {
        $since = now(BusinessDay::tz())->subDays(30)->toDateString();
        $sold = DB::table('pos_sales as s')->whereIn('s.store_id', $storeIds)->where('s.sale_date', '>=', BusinessDay::start($since))
            ->where(fn ($q) => $q->whereNull('s.status')->orWhereNotIn('s.status', ['CANCELLED', 'CANCELED']))
            ->join('pos_sale_items as i', 'i.pos_sale_id', '=', 's.id')
            ->groupBy('i.product_id')->selectRaw('i.product_id, SUM(i.quantity) as qty, MAX(s.sale_date) as last_sale')->get()->keyBy('product_id');

        return DB::table('stocks as h')->whereIn('h.store_id', $storeIds)
            ->join('products as p', 'p.id', '=', 'h.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->groupBy('h.product_id')
            ->selectRaw('h.product_id, MAX(p.name) as product, MAX(p.code) as code, MAX(c.name) as section, SUM(h.quantity) as stock, MAX(p.selling_price) as price')
            ->orderBy('product')->pipe(fn ($q) => WholeList::capped($q, 20000))
            ->map(function ($row) use ($sold) {
                $qty = (float) ($sold[$row->product_id]->qty ?? 0);
                $perDay = $qty / 30;

                return ['product' => $row->product, 'code' => $row->code, 'section' => $row->section ?? '-', 'stock' => (float) $row->stock, 'sold_30_days' => $qty,
                    'per_day' => round($perDay, 2), 'days_of_cover' => $perDay > 0 ? (int) floor((float) $row->stock / $perDay) : null,
                    'stock_value' => round((float) $row->stock * (float) $row->price, 2),
                    'last_sale' => isset($sold[$row->product_id]) ? substr(self::time($sold[$row->product_id]->last_sale), 0, 10) : '-',
                    'status' => match (true) {
                        (float) $row->stock <= 0 => 'Out of stock', $perDay <= 0 => 'No sales in 30 days', (float) $row->stock / $perDay < 7 => 'Under a week', default => 'OK',
                    }];
            })->sortBy(fn ($row) => $row['days_of_cover'] ?? PHP_INT_MAX)->values();
    }

    /** A stored time (UTC) as the shop's clock showed it. */
    private static function time(string $stored): string
    {
        return CarbonImmutable::parse($stored)->setTimezone(BusinessDay::tz())->format('Y-m-d H:i');
    }

    /** What each kind of stock movement is called, and where its document's number is. */
    private const MOVEMENTS = [
        'POS_SALE' => ['POS bill', 'pos_sales', 'invoice_no'], 'POS_RETURN' => ['POS return', 'pos_returns', 'return_no'],
        'DEALER_INVOICE' => ['Dealer invoice', 'dealer_invoices', 'invoice_no'], 'DEALER_RETURN' => ['Dealer return', 'dealer_invoice_returns', 'return_no'],
        'DIRECT_PURCHASE' => ['Direct purchase', 'direct_purchases', 'purchase_no'], 'PURCHASE_INVOICE' => ['Purchase invoice', 'purchase_invoices', 'invoice_no'],
        'PURCHASE_RETURN' => ['Purchase return', 'purchase_returns', 'return_no'], 'INVENTORY_ENTRY' => ['Inventory entry', 'inventory_entries', 'entry_no'],
        'STOCK_OUTWARD' => ['Stock transfer', 'stock_outwards', 'outward_no'], 'PHYSICAL_STOCK' => ['Stock audit', 'physical_stocks', 'audit_no'],
    ];

    /** Every movement of stock, newest first: what came in or went out, by which document, and the stock before and after. */
    private function stockTransactions(array $storeIds): Collection
    {
        $rows = DB::table('stock_transactions as h')->whereIn('h.store_id', $storeIds)
            ->leftJoin('products as p', 'p.id', '=', 'h.product_id')->leftJoin('stores as st', 'st.id', '=', 'h.store_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'h.variant_id')->leftJoin('sizes as z', 'z.id', '=', 'v.size_id')
            ->select('h.id', 'h.created_at', 'h.type', 'h.reference_type', 'h.reference_id', 'h.quantity', 'h.before_qty', 'h.after_qty', 'h.cost_price',
                'p.name as product', 'p.code', 'z.name as size', 'st.name as location')
            ->orderByDesc('h.id')->pipe(fn ($q) => WholeList::capped($q, 10000));
        $numbers = $rows->groupBy('reference_type')->map(function (Collection $same, string $type) {
            [, $table, $number] = self::MOVEMENTS[$type] ?? [null, null, null];

            return $table ? $same->pluck('reference_id')->filter()->unique()->chunk(1000)
                ->reduce(fn (array $found, Collection $ids) => $found + DB::table($table)->whereIn('id', $ids)->pluck($number, 'id')->all(), []) : [];
        });

        return $rows->map(function ($row) use ($numbers) {
            $number = $numbers[$row->reference_type][$row->reference_id] ?? null;

            return ['id' => $row->id, 'moved_at' => self::time($row->created_at), 'movement' => $row->type === 'IN' ? 'Stock in' : 'Stock out',
                'document' => self::MOVEMENTS[$row->reference_type][0] ?? ucfirst(strtolower(str_replace('_', ' ', (string) $row->reference_type))),
                'document_no' => $number && $row->reference_type === 'POS_SALE' ? (new PosSale)->forceFill(['invoice_no' => $number])->bill_no : $number ?? '-',
                'product' => $row->product ?? '-', 'code' => $row->code ?? '-', 'size' => $row->size ?? '-', 'location' => $row->location ?? '-', 'qty' => (float) $row->quantity,
                'before_qty' => (float) $row->before_qty, 'after_qty' => (float) $row->after_qty, 'cost_price' => (float) $row->cost_price];
        });
    }
}
