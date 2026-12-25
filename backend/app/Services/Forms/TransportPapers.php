<?php

namespace App\Services\Forms;

use App\Models\TransportEntry;
use App\Models\TransportIssue;
use App\Models\TransportReceipt;
use App\Services\Documents\DocumentNumberService;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The issue (goods collected from the booking office) and the receipt (goods in at the gate) of one transport entry.
 * Their pages save them with the entry, as issue_* and receipt_*; each entry has one of each.
 */
class TransportPapers
{
    private const ISSUE = ['issue_date', 'collected_by_id', 'items'];

    private const RECEIPT = ['receipt_date', 'received_by_id', 'security_inward_no', 'security_inward_date', 'bundles', 'boxes', 'weight', 'freight',
        'loading_charge_amount', 'loading_charge_paid', 'freight_charge_amount', 'freight_charge_paid', 'other_charges', 'items'];

    /** Saves whichever of the two this request brings, and gives it its number the first time. */
    public static function save(TransportEntry $entry, Request $request, int $storeId): void
    {
        $input = MasterFormData::normalize($request->all());

        if ($typed = self::typed($input, 'issue', self::ISSUE)) {
            $issue = TransportIssue::firstOrNew(['transport_entry_id' => $entry->id]);
            $issue->fill([...$typed, 'recipient_name' => self::employee($typed['collected_by_id'] ?? null, 'issue_collected_by_id')]);
            $issue->issue_date ??= BusinessDay::today();
            $issue->issue_no ??= DocumentNumberService::resolve($request, $storeId, 'ISSUE');
            $issue->status = $entry->receipts()->exists() ? 'closed' : 'issued';
            $issue->save();
        }

        if ($typed = self::typed($input, 'receipt', self::RECEIPT)) {
            $receipt = TransportReceipt::firstOrNew(['transport_entry_id' => $entry->id]);
            $receipt->fill([...$typed, 'received_by_name' => self::employee($typed['received_by_id'] ?? null, 'receipt_received_by_id')]);
            $receipt->total_charges = (float) $receipt->loading_charge_amount + (float) $receipt->freight_charge_amount + (float) $receipt->other_charges;
            $receipt->receipt_date ??= BusinessDay::today();
            $receipt->receipt_no ??= DocumentNumberService::resolve($request, $storeId, 'RCPT');
            $receipt->status = 'received';
            $receipt->save();
            // The goods are in: the issue is no longer open on the warehouse dashboard.
            $entry->issues()->update(['status' => 'closed']);
        }
    }

    /** @return array<string, mixed> what a saved paper adds to its entry: issue_no, issue_date, issue_items ... */
    public static function flat(TransportIssue|TransportReceipt $paper): array
    {
        [$stage, $columns] = $paper instanceof TransportIssue ? ['issue', self::ISSUE] : ['receipt', [...self::RECEIPT, 'total_charges']];
        $flat = [];
        foreach (["{$stage}_no", 'status', ...$columns] as $column) {
            $value = $paper->getAttribute($column);
            $flat[self::key($stage, $column)] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }

        return $flat;
    }

    private static function key(string $stage, string $column): string
    {
        return str_starts_with($column, "{$stage}_") ? $column : "{$stage}_{$column}";
    }

    /** @return array<string, mixed> the sent fields of one paper, by column; empty when the request is not about it */
    private static function typed(array $input, string $stage, array $columns): array
    {
        $typed = $rules = [];
        foreach ($columns as $column) {
            $key = self::key($stage, $column);
            if (array_key_exists($key, $input)) {
                $typed[$column] = $input[$key] === '' ? null : $input[$key];
            }
            $rules[$key] = match (true) {
                str_ends_with($column, '_date') => 'nullable|date',
                str_ends_with($column, '_id') => 'nullable|integer',
                str_ends_with($column, '_paid') => 'nullable|boolean',
                $column === 'items' => 'nullable|array',
                $column === 'security_inward_no' => 'nullable|string|max:100',
                default => 'nullable|numeric|min:0',
            };
        }
        Validator::make($input, $rules)->validate();

        return $typed;
    }

    private static function employee(mixed $id, string $field): ?string
    {
        if (! $id) {
            return null;
        }

        return StoreQuery::table('employees')->where('id', $id)->value('name')
            ?? throw ValidationException::withMessages([$field => 'Select an employee of this store.']);
    }
}
