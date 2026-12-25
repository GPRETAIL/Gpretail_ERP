<?php

namespace App\Services\Reports;

use App\Models\PosSale;
use App\Support\WholeList;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cancelled bills and purchase returns, for their reports. Cancelling removes the document, so they are read from the
 * Change Log, which keeps a copy of each since the day it was added. What was cancelled before that is not known.
 */
class CancelledDocuments
{
    public const ACTIONS = ['deleted', 'cancelled'];

    /** @param list<int> $storeIds */
    public static function bills(array $storeIds): Collection
    {
        return self::entries('pos_sales', $storeIds)->map(function (object $entry) {
            [$bill, $names] = self::document($entry);

            return [...self::common($entry), 'bill_no' => (new PosSale)->forceFill(['invoice_no' => (string) $entry->label])->bill_no,
                'sale_date' => isset($bill['sale_date']) ? Carbon::parse($bill['sale_date'])->toIso8601String() : null,
                'customer_name' => $names['customer_id'][$bill['customer_id'] ?? 0] ?? 'Walk-in Customer', 'cashier' => $names['user_id'][$bill['user_id'] ?? 0] ?? '-',
                'counter_name' => $bill['counter_name'] ?? '-', 'payment_mode' => ($bill['is_credit'] ?? 0) ? 'Credit' : $bill['payment_mode'] ?? '-',
                'total_qty' => (float) ($bill['total_qty'] ?? 0), 'discount_amount' => (float) ($bill['discount_amount'] ?? 0)];
        });
    }

    /** @param list<int> $storeIds */
    public static function purchaseReturns(array $storeIds): Collection
    {
        return self::entries('purchase_returns', $storeIds)->map(function (object $entry) {
            [$return, $names] = self::document($entry);

            return [...self::common($entry), 'return_no' => $entry->label ?: '-', 'return_date' => substr((string) ($return['return_date'] ?? ''), 0, 10),
                'supplier' => $names['supplier_id'][$return['supplier_id'] ?? 0] ?? '-', 'reason' => $return['reason'] ?? '-', 'status' => 'CANCELLED'];
        });
    }

    private static function entries(string $table, array $storeIds): Collection
    {
        return DB::table('audit_logs')->where('subject', $table)->whereIn('action', self::ACTIONS)->whereIn('store_id', $storeIds ?: [0])
            ->select('id', 'label', 'amount', 'user_name', 'document', 'created_at')->orderByDesc('id')->pipe(fn ($q) => WholeList::capped($q, 5000));
    }

    /** @return array{0: array<string, mixed>, 1: array<string, array<int, string>>} the document as it was, and the names it points at */
    private static function document(object $entry): array
    {
        $copy = json_decode((string) $entry->document, true) ?: [];

        return [$copy['record'] ?? [], $copy['names'] ?? []];
    }

    private static function common(object $entry): array
    {
        return ['id' => $entry->id, 'amount' => (float) $entry->amount, 'cancelled_by' => $entry->user_name ?? '-', 'cancelled_at' => Carbon::parse($entry->created_at)->toIso8601String()];
    }
}
