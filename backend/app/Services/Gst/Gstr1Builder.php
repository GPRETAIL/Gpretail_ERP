<?php

namespace App\Services\Gst;

use App\Services\Documents\DocumentNumberService;
use App\Support\BusinessDay;
use App\Support\Gst\GstStates;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * GSTR-1 (outward supplies) for one store's GSTIN and one month, built from POS bills, dealer invoices and their
 * returns. Amounts follow the books and the Sales tax report: a line's taxable value is its total less its tax, and a
 * bill marked IGST is inter-state (all IGST), otherwise the tax is split equally into CGST and SGST.
 *
 * Sections, as on the GST portal: B2B (customer has a GSTIN), B2CL (no GSTIN, inter-state, invoice above
 * B2CL_LIMIT), B2CS (every other sale without a GSTIN, by place of supply and rate, less its returns), CDNR (credit
 * notes to customers with a GSTIN), CDNUR (credit notes on B2CL invoices), HSN summary (B2B and B2C separately) and
 * documents issued.
 */
final class Gstr1Builder
{
    /** Invoice value above which an inter-state sale without a GSTIN is reported invoice by invoice (B2CL). */
    public const B2CL_LIMIT = 100000.0;

    /** Rates GST uses; a rate worked out from amounts is snapped to the nearest. */
    private const RATES = [0, 0.1, 0.25, 1, 1.5, 3, 5, 6, 7.5, 12, 18, 28, 40];

    /** The ERP's built-in state list (ConfigurationController defaults), used when a shop added none of its own. */
    private const DEFAULT_STATE_IDS = [1 => '33', 2 => '29', 3 => '32', 4 => '37'];

    private ?string $storeState = null;

    private array $configStates = [];

    public function build(int $storeId, string $month): array
    {
        ['store' => $store, 'from' => $from, 'to' => $to, 'lines' => $lines] = $this->outward($storeId, $month);

        $invoices = $lines->where('kind', 'invoice');
        $notes = $lines->where('kind', 'note');
        $isB2cl = fn (array $line) => ! $line['registered'] && $line['inter'] && $line['doc_value'] > self::B2CL_LIMIT;

        $b2b = $this->byDocumentAndRate($invoices->where('registered', true));
        $b2cl = $this->byDocumentAndRate($invoices->reject(fn ($l) => $l['registered'])->filter($isB2cl));
        $cdnr = $this->byDocumentAndRate($notes->where('registered', true));
        $cdnur = $this->byDocumentAndRate($notes->reject(fn ($l) => $l['registered'])->filter($isB2cl));
        // Returns of small B2C sales are not reported note by note: they reduce B2CS for their place and rate.
        $b2cs = $this->b2cs($lines->reject(fn ($l) => $l['registered'] || $isB2cl($l)));

        $warnings = [];
        if (! GstStates::isGstin($store?->gstin)) {
            $warnings[] = 'This store has no valid GSTIN. Add it in the store settings before filing.';
        }
        if ($this->storeState === null) {
            $warnings[] = 'The store\'s state could not be matched to a GST state code. Check the store\'s state.';
        }
        $noHsn = $lines->filter(fn ($l) => $l['hsn'] === '')->pluck('product')->unique()->values();
        if ($noHsn->isNotEmpty()) {
            $warnings[] = $noHsn->count().' product(s) sold without an HSN code: '.$noHsn->take(10)->implode(', ').($noHsn->count() > 10 ? ', and more' : '').'.';
        }
        $uneven = $this->billsWithUnevenTax($lines);
        if ($uneven->isNotEmpty()) {
            $warnings[] = 'The GST of '.$uneven->count().' dealer bill(s) is not what the rate of their items gives, because a tax line, discount or charge was added to the whole bill: '
                .$uneven->take(10)->implode(', ').($uneven->count() > 10 ? ', and more' : '').'. Check them before filing.';
        }
        $unknownPlace = $lines->filter(fn ($l) => $l['pos'] === null)->count();
        if ($unknownPlace > 0) {
            $warnings[] = $unknownPlace.' line(s) have no matched place of supply. Set the customer\'s state or the store\'s state.';
        }

        return [
            'store' => ['id' => $store?->id, 'name' => $store?->name, 'gstin' => $store?->gstin ? strtoupper($store->gstin) : null,
                'state' => GstStates::label($this->storeState)],
            'month' => $month, 'from' => $from, 'to' => $to,
            'summary' => $this->summary(compact('b2b', 'b2cl', 'b2cs', 'cdnr', 'cdnur')),
            'b2b' => $b2b, 'b2cl' => $b2cl, 'b2cs' => $b2cs, 'cdnr' => $cdnr, 'cdnur' => $cdnur,
            'hsn_b2b' => $this->hsn($lines->where('registered', true)),
            'hsn_b2c' => $this->hsn($lines->where('registered', false)),
            'docs' => $this->documents($storeId, $from, $to),
            'warnings' => $warnings,
        ];
    }

    /**
     * The month's outward lines (sales and credit notes) in one shape, with the store and its state. GSTR-3B builds
     * its outward tables from these, so both returns always agree.
     *
     * @return array{store: ?object, store_state: ?string, from: string, to: string, lines: Collection}
     */
    public function outward(int $storeId, string $month): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $from = $start->toDateString();
        $to = $start->copy()->endOfMonth()->toDateString();

        $store = DB::table('stores')->where('id', $storeId)->first(['id', 'name', 'gstin', 'state', 'state_code']);
        $this->storeState = GstStates::fromGstin($store?->gstin) ?? GstStates::code($store?->state_code) ?? GstStates::code($store?->state);
        $this->configStates = DB::table('system_configurations')
            ->where(fn ($q) => $q->whereIn('key', ['state', 'STATE'])->orWhereIn('config_key', ['state', 'STATE'])->orWhereIn('group', ['state', 'STATE']))
            ->get(['id', 'value', 'config_value', 'code'])
            ->mapWithKeys(fn ($row) => [(int) $row->id => GstStates::code($row->code) ?? GstStates::code($row->value ?? $row->config_value)])
            ->all();

        $lines = $this->posSales($storeId, $from, $to)
            ->concat($this->dealerInvoices($storeId, $from, $to))
            ->concat($this->posReturns($storeId, $from, $to))
            ->concat($this->dealerReturns($storeId, $from, $to));

        return ['store' => $store, 'store_state' => $this->storeState, 'from' => $from, 'to' => $to, 'lines' => $lines];
    }

    private function posSales(int $storeId, string $from, string $to): Collection
    {
        return DB::table('pos_sales as h')
            ->join('pos_sale_items as i', 'i.pos_sale_id', '=', 'h.id')
            ->leftJoin('customers as c', 'c.id', '=', 'h.customer_id')
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->where('h.store_id', $storeId)->whereBetween('h.sale_date', BusinessDay::range($from, $to))
            ->where(fn ($q) => $q->whereNull('h.status')->orWhereNotIn('h.status', ['CANCELLED', 'CANCELED']))
            ->get(['h.id', 'h.invoice_no', 'h.sale_date', 'h.grand_total', 'h.igst', 'h.place_of_supply_state_id',
                'c.name as customer', 'c.gstin', 'c.state as customer_state', 'i.subtotal', 'i.tax_amount', 'i.tax_rate',
                'i.quantity', 'p.name as product', 'p.hsn_code', 'p.unit'])
            ->map(fn ($r) => $this->line('invoice', 'pos', $r->id, $r->invoice_no, $this->day($r->sale_date), (float) $r->grand_total,
                $r, (float) $r->subtotal - (float) $r->tax_amount, (float) $r->tax_amount, (float) $r->tax_rate,
                (bool) $r->igst, $this->configStates[(int) $r->place_of_supply_state_id] ?? self::DEFAULT_STATE_IDS[(int) $r->place_of_supply_state_id] ?? null));
    }

    private function dealerInvoices(int $storeId, string $from, string $to): Collection
    {
        return $this->shareBillAmounts(DB::table('dealer_invoices as h')
            ->join('dealer_invoice_items as i', 'i.dealer_invoice_id', '=', 'h.id')
            ->leftJoin('customers as c', 'c.id', '=', 'h.customer_id')
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->where('h.store_id', $storeId)->whereDate('h.invoice_date', '>=', $from)->whereDate('h.invoice_date', '<=', $to)
            ->whereNull('h.cancelled_at')
            ->where(fn ($q) => $q->whereNull('h.status')->orWhereNotIn('h.status', ['CANCELLED', 'CANCELED']))
            ->get(['h.id', 'h.invoice_no', 'h.invoice_date', 'h.grand_total', 'h.tax_amount as bill_tax', 'c.name as customer', 'c.gstin',
                'c.state as customer_state', 'i.total', 'i.tax_amount', 'i.quantity', 'p.name as product', 'p.hsn_code', 'p.unit'])
            ->map(function ($r) {
                $taxable = (float) $r->total - (float) $r->tax_amount;

                return $this->line('invoice', 'dealer', $r->id, $r->invoice_no, $r->invoice_date, (float) $r->grand_total,
                    $r, $taxable, (float) $r->tax_amount, $this->rate($taxable, (float) $r->tax_amount), null, null, ['bill_tax' => (float) $r->bill_tax]);
            }));
    }

    private function posReturns(int $storeId, string $from, string $to): Collection
    {
        return DB::table('pos_returns as h')
            ->join('pos_return_items as i', 'i.pos_return_id', '=', 'h.id')
            ->leftJoin('pos_sales as s', 's.id', '=', 'h.pos_sale_id')
            ->leftJoin('customers as c', 'c.id', '=', DB::raw('COALESCE(h.customer_id, s.customer_id)'))
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->where('h.store_id', $storeId)->whereBetween('h.return_date', BusinessDay::range($from, $to))
            ->where(fn ($q) => $q->whereNull('h.status')->orWhereNotIn('h.status', ['CANCELLED', 'CANCELED']))
            ->get(['h.id', 'h.return_no', 'h.return_date', 'h.total_refund', 's.invoice_no as original_no', 's.sale_date as original_date',
                's.grand_total as original_value', 's.igst', 's.place_of_supply_state_id', 'c.name as customer', 'c.gstin',
                'c.state as customer_state', 'i.subtotal', 'i.tax_amount', 'i.tax_rate', 'i.quantity', 'p.name as product', 'p.hsn_code', 'p.unit'])
            ->map(fn ($r) => $this->line('note', 'pos', $r->id, $r->return_no, $this->day($r->return_date), (float) $r->total_refund,
                $r, (float) $r->subtotal - (float) $r->tax_amount, (float) $r->tax_amount, (float) $r->tax_rate,
                (bool) $r->igst, $this->configStates[(int) $r->place_of_supply_state_id] ?? self::DEFAULT_STATE_IDS[(int) $r->place_of_supply_state_id] ?? null,
                ['original_no' => $r->original_no ? self::printed('pos_sales', $r->original_no) : null, 'original_date' => $this->day($r->original_date),
                    'original_value' => (float) $r->original_value]));
    }

    private function dealerReturns(int $storeId, string $from, string $to): Collection
    {
        return $this->shareBillAmounts(DB::table('dealer_invoice_returns as h')
            ->join('dealer_invoice_return_items as i', 'i.dealer_invoice_return_id', '=', 'h.id')
            ->leftJoin('dealer_invoices as d', 'd.id', '=', 'h.dealer_invoice_id')
            ->leftJoin('customers as c', 'c.id', '=', 'h.customer_id')
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->where('h.store_id', $storeId)->whereDate('h.return_date', '>=', $from)->whereDate('h.return_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('h.status')->orWhereNotIn('h.status', ['CANCELLED', 'CANCELED']))
            ->get(['h.id', 'h.return_no', 'h.return_date', 'h.grand_total', 'h.tax_amount as bill_tax', 'd.invoice_no as original_no', 'd.invoice_date as original_date',
                'd.grand_total as original_value', 'c.name as customer', 'c.gstin', 'c.state as customer_state', 'i.total', 'i.tax_amount',
                'i.quantity', 'p.name as product', 'p.hsn_code', 'p.unit'])
            ->map(function ($r) {
                $taxable = (float) $r->total - (float) $r->tax_amount;

                return $this->line('note', 'dealer', $r->id, $r->return_no, $r->return_date, (float) $r->grand_total,
                    $r, $taxable, (float) $r->tax_amount, $this->rate($taxable, (float) $r->tax_amount), null, null,
                    ['original_no' => $r->original_no ? self::printed('dealer_invoices', $r->original_no) : null, 'original_date' => $r->original_date ? substr((string) $r->original_date, 0, 10) : null,
                        'original_value' => (float) $r->original_value, 'bill_tax' => (float) $r->bill_tax]);
            }));
    }

    /**
     * A dealer bill can have a tax line, a discount and a charge for the whole bill. They are shared over its items by
     * value, so the bill's taxable value and GST here are what the dealer was billed and what the books hold. The extra
     * tax goes to the items that carry GST; when none does, the bill's own rate is worked out from its totals.
     */
    private function shareBillAmounts(Collection $lines): Collection
    {
        return $lines->groupBy('doc_id')->flatMap(function (Collection $bill) {
            $taxOf = fn (array $line) => $line['igst'] + $line['cgst'] + $line['sgst'];
            ['doc_value' => $total, 'bill_tax' => $billTax] = $bill->first();
            $extraTax = round($billTax - $bill->sum($taxOf), 2);
            $extraValue = round($total - $billTax - $bill->sum('taxable'), 2);
            if (abs($extraTax) < 0.005 && abs($extraValue) < 0.005) {
                return $bill;
            }
            $taxed = $bill->contains(fn (array $line) => $line['rate'] > 0);
            $value = $bill->sum('taxable');
            $taxedValue = $bill->sum(fn (array $line) => ! $taxed || $line['rate'] > 0 ? $line['taxable'] : 0);
            $rate = $this->rate($total - $billTax, $billTax);

            return $bill->map(function (array $line) use ($bill, $taxOf, $extraTax, $extraValue, $taxed, $value, $taxedValue, $rate) {
                $tax = $taxOf($line) + $extraTax * match (true) {
                    $taxed && $line['rate'] <= 0 => 0,
                    $taxedValue > 0 => $line['taxable'] / $taxedValue,
                    default => 1 / $bill->count(),
                };
                $line['taxable'] += $extraValue * ($value > 0 ? $line['taxable'] / $value : 1 / $bill->count());
                $line['rate'] = $taxed ? $line['rate'] : $rate;
                $line['igst'] = $line['inter'] ? $tax : 0.0;
                $line['cgst'] = $line['inter'] ? 0.0 : $tax / 2;
                $line['sgst'] = $line['inter'] ? 0.0 : $tax / 2;

                return $line;
            });
        });
    }

    /** Numbers of the dealer bills whose GST differs from their items' rate by more than a rupee: the portal checks this. */
    private function billsWithUnevenTax(Collection $lines): Collection
    {
        return $lines->where('source', 'dealer')->groupBy('doc_id')
            ->filter(fn (Collection $bill) => abs($bill->sum(fn (array $line) => $line['igst'] + $line['cgst'] + $line['sgst'] - $line['taxable'] * $line['rate'] / 100)) > 1)
            ->map(fn (Collection $bill) => $bill->first()['doc_no'])->values();
    }

    /**
     * One bill line in a common shape. $igst is the bill's own IGST flag (null for dealer documents, which have none:
     * they are inter-state when the customer's state differs from the store's). $billState is the state chosen on the bill.
     */
    private function line(string $kind, string $source, int $docId, ?string $docNo, $docDate, float $docValue, object $row,
        float $taxable, float $tax, float $rate, ?bool $igst, ?string $billState, array $original = []): array
    {
        $gstin = strtoupper(trim((string) ($row->gstin ?? '')));
        $registered = GstStates::isGstin($gstin);
        $customerState = $registered ? GstStates::fromGstin($gstin) : GstStates::code($row->customer_state ?? null);
        $inter = $igst ?? ($customerState !== null && $this->storeState !== null && $customerState !== $this->storeState);
        // Place of supply: a registered customer's own state; else the state chosen on an inter-state bill, the
        // customer's state, then the store's. An intra-state sale is supplied in the store's state.
        $pos = $registered ? $customerState : ($inter ? ($billState ?? $customerState ?? $this->storeState) : $this->storeState);
        $cgst = $inter ? 0.0 : round($tax / 2, 2);

        return [
            'kind' => $kind, 'source' => $source, 'doc_id' => $source.':'.$docId, 'doc_no' => self::printed(['pos.invoice' => 'pos_sales', 'dealer.invoice' => 'dealer_invoices', 'pos.note' => 'pos_returns', 'dealer.note' => 'dealer_invoice_returns']["$source.$kind"], (string) $docNo),
            'doc_date' => substr((string) $docDate, 0, 10), 'doc_value' => round($docValue, 2),
            'customer' => $row->customer ?? null, 'gstin' => $registered ? $gstin : null, 'registered' => $registered,
            'pos' => $pos, 'inter' => $inter, 'rate' => $rate,
            'taxable' => $taxable, 'igst' => $inter ? $tax : 0.0, 'cgst' => $cgst, 'sgst' => $inter ? 0.0 : $tax - $cgst,
            'hsn' => trim((string) ($row->hsn_code ?? '')), 'uqc' => strtoupper(trim((string) ($row->unit ?? ''))) ?: 'NOS',
            'qty' => (float) ($row->quantity ?? 0), 'product' => (string) ($row->product ?? ''),
        ] + $original;
    }

    /** The number the customer's paper shows, which GSTR-1 has to match. A POS return prints its full number. */
    private static function printed(string $table, string $number): string
    {
        $letter = ['pos_sales' => '', 'dealer_invoices' => 'D', 'dealer_invoice_returns' => 'DR'][$table] ?? null;

        return $letter === null ? $number : DocumentNumberService::short($number, $letter);
    }

    /** The India day of a POS bill or return: they are saved with a time, in UTC. The books use the same day. */
    private function day(?string $time): ?string
    {
        return $time ? Carbon::parse($time, 'UTC')->setTimezone(BusinessDay::tz())->toDateString() : null;
    }

    private function rate(float $taxable, float $tax): float
    {
        if ($taxable <= 0 || $tax <= 0) {
            return 0.0;
        }
        $raw = $tax / $taxable * 100;

        return (float) collect(self::RATES)->sortBy(fn ($rate) => abs($rate - $raw))->first();
    }

    /** One row per document and rate: what B2B, B2CL, CDNR and CDNUR list. */
    private function byDocumentAndRate(Collection $lines): array
    {
        return $lines->groupBy(fn ($l) => $l['doc_id'].'|'.$l['rate'])->map(function (Collection $group) {
            $first = $group->first();

            return [
                'doc_no' => $first['doc_no'], 'doc_date' => $first['doc_date'], 'doc_value' => $first['doc_value'],
                'customer' => $first['customer'], 'gstin' => $first['gstin'],
                'place_of_supply' => GstStates::label($first['pos']), 'inter' => $first['inter'],
                'reverse_charge' => 'N', 'rate' => $first['rate'],
                'original_no' => $first['original_no'] ?? null, 'original_date' => $first['original_date'] ?? null,
            ] + $this->sums($group);
        })->sortBy([['doc_date', 'asc'], ['doc_no', 'asc']])->values()->all();
    }

    /** B2CS: sales without a GSTIN by place of supply and rate; their credit notes subtract. */
    private function b2cs(Collection $lines): array
    {
        return $lines->groupBy(fn ($l) => ($l['pos'] ?? '').'|'.$l['rate'].'|'.($l['inter'] ? 'I' : 'L'))->map(function (Collection $group) {
            $first = $group->first();
            $signed = $group->map(fn ($l) => $l['kind'] === 'note' ? $this->negate($l) : $l);

            return ['place_of_supply' => GstStates::label($first['pos']), 'inter' => $first['inter'], 'type' => 'OE', 'rate' => $first['rate']]
                + $this->sums($signed);
        })->filter(fn ($row) => abs($row['taxable']) >= 0.005 || abs($row['igst'] + $row['cgst'] + $row['sgst']) >= 0.005)
            ->sortBy([['place_of_supply', 'asc'], ['rate', 'asc']])->values()->all();
    }

    /** HSN summary: quantity and amounts by HSN, unit and rate; credit notes subtract. */
    private function hsn(Collection $lines): array
    {
        return $lines->groupBy(fn ($l) => $l['hsn'].'|'.$l['uqc'].'|'.$l['rate'])->map(function (Collection $group) {
            $first = $group->first();
            $signed = $group->map(fn ($l) => $l['kind'] === 'note' ? $this->negate($l) : $l);

            return ['hsn' => $first['hsn'], 'description' => $first['product'], 'uqc' => $first['uqc'], 'rate' => $first['rate'],
                'qty' => round($signed->sum('qty'), 3)] + $this->sums($signed) + ['total_value' => round($signed->sum(fn ($l) => $l['taxable'] + $l['igst'] + $l['cgst'] + $l['sgst']), 2)];
        })->filter(fn ($row) => abs($row['taxable']) >= 0.005 || abs($row['qty']) > 0)
            ->sortBy([['hsn', 'asc'], ['rate', 'asc']])->values()->all();
    }

    /** Documents issued (Table 13): number range, count and cancelled count per document series. */
    private function documents(int $storeId, string $from, string $to): array
    {
        $series = [
            ['Invoices for outward supply', 'pos_sales', 'invoice_no', 'sale_date'],
            ['Invoices for outward supply', 'dealer_invoices', 'invoice_no', 'invoice_date'],
            ['Credit note', 'pos_returns', 'return_no', 'return_date'],
            ['Credit note', 'dealer_invoice_returns', 'return_no', 'return_date'],
        ];
        $rows = [];
        foreach ($series as [$nature, $table, $number, $date]) {
            $docs = DB::table($table)->where('store_id', $storeId)
                ->when(str_starts_with($table, 'pos_'), fn ($q) => $q->whereBetween($date, BusinessDay::range($from, $to)),
                    fn ($q) => $q->whereDate($date, '>=', $from)->whereDate($date, '<=', $to))
                ->orderBy($number)->get([$number.' as no', 'status']);
            if ($docs->isEmpty()) {
                continue;
            }
            $cancelled = $docs->filter(fn ($d) => in_array(strtoupper((string) $d->status), ['CANCELLED', 'CANCELED'], true))->count();
            $rows[] = ['nature' => $nature, 'from' => self::printed($table, $docs->first()->no), 'to' => self::printed($table, $docs->last()->no),
                'total' => $docs->count(), 'cancelled' => $cancelled, 'net_issued' => $docs->count() - $cancelled];
        }

        return $rows;
    }

    private function summary(array $sections): array
    {
        $out = [];
        foreach ($sections as $name => $rows) {
            $rows = collect($rows);
            $sign = in_array($name, ['cdnr', 'cdnur'], true) ? -1 : 1;
            $out[$name] = ['records' => $rows->count(), 'taxable' => round($rows->sum('taxable'), 2),
                'igst' => round($rows->sum('igst'), 2), 'cgst' => round($rows->sum('cgst'), 2), 'sgst' => round($rows->sum('sgst'), 2), 'sign' => $sign];
        }
        $net = fn (string $key) => round(collect($out)->sum(fn ($s) => $s['sign'] * $s[$key]), 2);
        $out['total'] = ['taxable' => $net('taxable'), 'igst' => $net('igst'), 'cgst' => $net('cgst'), 'sgst' => $net('sgst')];
        $out['total']['tax'] = round($out['total']['igst'] + $out['total']['cgst'] + $out['total']['sgst'], 2);

        return $out;
    }

    private function sums(Collection $lines): array
    {
        return ['taxable' => round($lines->sum('taxable'), 2), 'igst' => round($lines->sum('igst'), 2),
            'cgst' => round($lines->sum('cgst'), 2), 'sgst' => round($lines->sum('sgst'), 2), 'cess' => 0.0];
    }

    private function negate(array $line): array
    {
        foreach (['taxable', 'igst', 'cgst', 'sgst', 'qty'] as $key) {
            $line[$key] = -$line[$key];
        }

        return $line;
    }
}
