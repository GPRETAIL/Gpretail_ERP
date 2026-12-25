<?php

namespace App\Services\Gst;

use App\Services\Accounting\LedgerPoster;
use App\Support\Gst\GstStates;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * GSTR-3B (monthly summary return) for one store's GSTIN and one month.
 *
 * - 3.1 Outward supplies, from the same lines as GSTR-1 (sales less credit notes): taxable at a rate above zero, and
 *   nil-rated / exempt at zero.
 * - 3.2 Inter-state supplies to buyers without a GSTIN, by place of supply.
 * - 4 Input tax credit from direct purchases and purchase invoices, less purchase returns.
 * - 5 Exempt and nil-rated purchases (no GST charged), split inter-state and intra-state.
 * - 6.1 Tax to pay: output tax less credit, set off in the order the law sets (IGST credit first, then CGST and
 *   SGST credit against their own head and IGST; CGST credit never pays SGST, nor the reverse).
 */
final class Gstr3bBuilder
{
    /** Statuses the books leave out (LedgerPoster::CLOSED). */
    private const CLOSED = ['CANCELLED', 'CANCELED', 'VOID', 'DRAFT', 'REJECTED'];

    public function __construct(private Gstr1Builder $gstr1) {}

    public function build(int $storeId, string $month): array
    {
        ['store' => $store, 'store_state' => $storeState, 'from' => $from, 'to' => $to, 'lines' => $lines] = $this->gstr1->outward($storeId, $month);
        $signed = $lines->map(fn ($l) => $l['kind'] === 'note' ? $this->negate($l) : $l);

        $outward = [
            'taxable' => $this->taxSums($signed->filter(fn ($l) => $l['rate'] > 0)),
            'nil_exempt' => $this->taxSums($signed->filter(fn ($l) => $l['rate'] <= 0)),
        ];
        $interB2c = $signed->filter(fn ($l) => ! $l['registered'] && $l['inter'])
            ->groupBy(fn ($l) => $l['pos'] ?? '')
            ->map(fn (Collection $group, $pos) => ['place_of_supply' => GstStates::label($pos ?: null)] + $this->taxSums($group))
            ->filter(fn ($row) => abs($row['taxable']) >= 0.005)->sortBy('place_of_supply')->values()->all();

        $purchases = $this->purchases($storeId, $from, $to, $storeState);
        $itc = $this->taxSums($purchases);
        $exempt = $purchases->filter(fn ($p) => abs($p['igst'] + $p['cgst'] + $p['sgst']) < 0.005);

        $liability = ['igst' => $outward['taxable']['igst'] + $outward['nil_exempt']['igst'],
            'cgst' => $outward['taxable']['cgst'] + $outward['nil_exempt']['cgst'],
            'sgst' => $outward['taxable']['sgst'] + $outward['nil_exempt']['sgst']];

        $warnings = [];
        if (! GstStates::isGstin($store?->gstin)) {
            $warnings[] = 'This store has no valid GSTIN. Add it in the store settings before filing.';
        }
        $unregisteredSuppliers = $purchases->filter(fn ($p) => ! $p['supplier_gstin'] && abs($p['igst'] + $p['cgst'] + $p['sgst']) >= 0.005)->count();
        if ($unregisteredSuppliers > 0) {
            $warnings[] = $unregisteredSuppliers.' purchase(s) with GST are from suppliers without a valid GSTIN. Credit is only allowed when the supplier is registered and has filed; check before claiming.';
        }

        return [
            'store' => ['id' => $store?->id, 'name' => $store?->name, 'gstin' => $store?->gstin ? strtoupper($store->gstin) : null,
                'state' => GstStates::label($storeState)],
            'month' => $month, 'from' => $from, 'to' => $to,
            'outward' => $outward,
            'inter_state_b2c' => $interB2c,
            'itc' => ['all_other' => $itc, 'reversed' => $this->zero(), 'net' => $itc],
            'exempt_inward' => [
                'inter' => round($exempt->where('inter', true)->sum('taxable'), 2),
                'intra' => round($exempt->where('inter', false)->sum('taxable'), 2),
            ],
            'payment' => $this->setOff($liability, ['igst' => $itc['igst'], 'cgst' => $itc['cgst'], 'sgst' => $itc['sgst']]),
            'warnings' => $warnings,
        ];
    }

    /** Purchase documents as signed tax lines (returns negative), one per document. */
    private function purchases(int $storeId, string $from, string $to, ?string $storeState): Collection
    {
        $open = fn ($q, string $column) => $q->where(fn ($w) => $w->whereNull($column)->orWhereNotIn(DB::raw("UPPER($column)"), self::CLOSED));
        $interFor = fn (?string $gstin, ?string $state) => (($supplier = GstStates::fromGstin($gstin) ?? GstStates::code($state)) !== null
            && $storeState !== null && $supplier !== $storeState);

        $direct = DB::table('direct_purchases as h')->leftJoin('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->where('h.store_id', $storeId)->whereDate(DB::raw('COALESCE(h.purchase_date, h.created_at)'), '>=', $from)
            ->whereDate(DB::raw('COALESCE(h.purchase_date, h.created_at)'), '<=', $to)
            ->tap(fn ($q) => $open($q, 'h.status'))->tap(fn ($q) => LedgerPoster::withoutDrafts($q, 'h'))
            ->get(['h.total_amount', 'h.total', 'h.tax_amount', 'h.igst', 's.gstin', 's.state'])
            ->map(fn ($r) => $this->purchaseLine((float) ($r->total_amount ?: $r->total), (float) $r->tax_amount,
                $r->igst !== null ? (bool) $r->igst : $interFor($r->gstin, $r->state), $r->gstin, 1));

        $invoices = DB::table('purchase_invoices as h')->leftJoin('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->where('h.store_id', $storeId)->whereDate(DB::raw('COALESCE(h.invoice_date, h.created_at)'), '>=', $from)
            ->whereDate(DB::raw('COALESCE(h.invoice_date, h.created_at)'), '<=', $to)
            ->tap(fn ($q) => $open($q, 'h.status'))
            ->get(['h.grand_total', 'h.tax_amount', 's.gstin', 's.state'])
            ->map(fn ($r) => $this->purchaseLine((float) $r->grand_total, (float) $r->tax_amount, $interFor($r->gstin, $r->state), $r->gstin, 1));

        $returns = DB::table('purchase_returns as h')->leftJoin('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->where('h.store_id', $storeId)->whereDate(DB::raw('COALESCE(h.return_date, h.created_at)'), '>=', $from)
            ->whereDate(DB::raw('COALESCE(h.return_date, h.created_at)'), '<=', $to)
            ->tap(fn ($q) => $open($q, 'h.status'))
            ->get(['h.*', 's.gstin', 's.state'])
            ->map(function ($r) use ($interFor) {
                // As LedgerPoster books it: tax_amount is inside total_amount; without it (an older return) the GST is on the lines and comes on top.
                $inclusive = isset($r->tax_amount);
                $tax = $inclusive ? (float) $r->tax_amount : (float) DB::table('purchase_return_items')->where('purchase_return_id', $r->id)->sum('tax_amount');

                return $this->purchaseLine((float) $r->total_amount + ($inclusive ? 0 : $tax), $tax, $interFor($r->gstin, $r->state), $r->gstin, -1);
            });

        return $direct->concat($invoices)->concat($returns)->values();
    }

    private function purchaseLine(float $total, float $tax, bool $inter, ?string $gstin, int $sign): array
    {
        $cgst = $inter ? 0.0 : round($tax / 2, 2);

        return ['taxable' => $sign * ($total - $tax), 'igst' => $sign * ($inter ? $tax : 0.0), 'cgst' => $sign * $cgst,
            'sgst' => $sign * ($inter ? 0.0 : $tax - $cgst), 'inter' => $inter,
            'supplier_gstin' => GstStates::isGstin($gstin) ? strtoupper(trim((string) $gstin)) : null];
    }

    /**
     * 6.1: liability less credit by the set-off order (section 49 and rule 88A). IGST credit is used first, on IGST
     * then on CGST and SGST (put where the head's own credit falls short, so less cash is paid); then CGST credit on
     * CGST then IGST, and SGST credit on SGST then IGST.
     */
    public function setOff(array $liability, array $credit): array
    {
        $due = array_map(fn ($v) => max(0.0, round($v, 2)), $liability);
        $left = array_map(fn ($v) => max(0.0, round($v, 2)), $credit);
        $used = ['igst' => ['igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0], 'cgst' => ['igst' => 0.0, 'cgst' => 0.0], 'sgst' => ['igst' => 0.0, 'sgst' => 0.0]];
        $apply = function (string $from, string $to, ?float $cap = null) use (&$due, &$left, &$used) {
            $amount = round(min($left[$from], $due[$to], $cap ?? INF), 2);
            if ($amount > 0) {
                $left[$from] = round($left[$from] - $amount, 2);
                $due[$to] = round($due[$to] - $amount, 2);
                $used[$from][$to] = round($used[$from][$to] + $amount, 2);
            }
        };

        $apply('igst', 'igst');
        // IGST credit left over goes first where CGST/SGST credit cannot cover the head, then anywhere.
        $apply('igst', 'cgst', max(0.0, $due['cgst'] - $left['cgst']));
        $apply('igst', 'sgst', max(0.0, $due['sgst'] - $left['sgst']));
        $apply('igst', 'cgst');
        $apply('igst', 'sgst');
        $apply('cgst', 'cgst');
        $apply('cgst', 'igst');
        $apply('sgst', 'sgst');
        $apply('sgst', 'igst');

        return [
            'liability' => array_map(fn ($v) => round($v, 2), $liability),
            'credit_used' => $used,
            'cash' => $due + ['total' => round(array_sum($due), 2)],
            'credit_carried_forward' => $left,
        ];
    }

    private function taxSums(Collection $lines): array
    {
        return ['taxable' => round($lines->sum('taxable'), 2), 'igst' => round($lines->sum('igst'), 2),
            'cgst' => round($lines->sum('cgst'), 2), 'sgst' => round($lines->sum('sgst'), 2), 'cess' => 0.0];
    }

    private function zero(): array
    {
        return ['taxable' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'cess' => 0.0];
    }

    private function negate(array $line): array
    {
        foreach (['taxable', 'igst', 'cgst', 'sgst', 'qty'] as $key) {
            $line[$key] = -$line[$key];
        }

        return $line;
    }
}
