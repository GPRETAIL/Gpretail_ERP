<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Transport;
use App\Models\TransportEntry;
use App\Models\TransportEntryAttachment;
use App\Models\TransportIssue;
use App\Services\Documents\DocumentNumberService;
use App\Services\Forms\MasterFormData;
use App\Services\Forms\TransportPapers;
use App\Services\Settings\ChangeLog;
use App\Services\Tenancy\StoreQuery;
use App\Support\GroupAggregationService;
use App\Support\ListSearch;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TransportEntryController extends Controller
{
    public function __construct(
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    private const SHOWN = ['transport', 'issues', 'receipts', 'supplier:id,name', 'company:id,name', 'fromCity:id,value,config_value', 'receivingCity:id,value,config_value'];

    private function filteredQuery(Request $request)
    {
        $query = TransportEntry::with(self::SHOWN);

        ListSearch::apply($query, $request, [
            'lr_no' => 'lr_no', 'lr_date' => ListSearch::day('lr_date'), 'lr_mode' => 'master_details->lr_mode', 'transport' => 'transport.name', 'place' => ['source', 'destination'],
            // The list shows the entry's own number when no LR entry number was typed.
            'lr_entry_no' => fn ($q, string $text) => $q->where('master_details->lr_entry_no', 'like', "%{$text}%")->orWhere('id', $text),
            'supplier' => fn ($q, string $text) => $this->whereSupplier($q, $text),
            'from_city' => fn ($q, string $text) => $this->whereNamed($q, 'from_city_id', 'system_configurations', ['value', 'config_value'], $text),
            'receiving_city' => fn ($q, string $text) => $this->whereNamed($q, 'receiving_city_id', 'system_configurations', ['value', 'config_value'], $text),
        ], ['lr_no', 'lr_entry_no', 'place', 'transport', 'supplier', 'from_city', 'receiving_city']);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return $query;
    }

    private function whereSupplier($query, string $text): void
    {
        $this->whereNamed($query, 'supplier_id', 'suppliers', ['name'], $text);
        $query->orWhere('master_details->supplier_name', 'like', "%{$text}%");
    }

    /** Supplier and cities are kept as numbers among the entry's details, some as text: finds those of the records named like $text. */
    private function whereNamed($query, string $key, string $table, array $names, string $text): void
    {
        $ids = StoreQuery::table($table)->where(fn ($q) => $q->whereAny($names, 'like', "%{$text}%"))->limit(1000)->pluck('id')->all();
        $query->whereIn("master_details->{$key}", [...$ids, ...array_map(strval(...), $ids)]);
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'transport_entries', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        if ($request->boolean('all') || $request->input('limit') == 500 || $request->input('limit') == 1000) {
            [$items, $whole] = WholeList::read($query, $request, ['created_at' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $items,
                ...$whole,
            ]);
        }

        $result = $this->paginationService->paginate($query, 'transport_entries', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'lr_no', 'lr_date', 'created_at'],
        ]);

        return response()->json($result);
    }

    public function store(Request $request)
    {
        $request->merge($this->formData($request, new TransportEntry));
        $validator = Validator::make($request->all(), [
            'lr_no' => 'nullable|string|max:100|unique:transport_entries,lr_no',
            'lr_date' => 'nullable|date',
            'transport_id' => 'nullable|exists:transports,id',
            'packages_count' => 'nullable|integer',
            'weight_kg' => 'nullable|numeric',
            'freight_charges' => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $transportId = $request->input('transport_id');
        if (! $transportId) {
            $defaultTransport = Transport::first();
            $transportId = $defaultTransport ? $defaultTransport->id : Transport::create([
                'name' => 'Default Transport',
                'code' => 'TRP_DEF',
            ])->id;
        }

        // Use the validated store context for collision-safe local/cloud numbering.
        $storeId = (int) $this->resolveStoreId($request, 1);
        $lrNo = $request->input('lr_no') ?: DocumentNumberService::resolve($request, $storeId, 'LR');

        $entry = TransportEntry::create([
            'transport_id' => $transportId,
            'lr_no' => $lrNo,
            'lr_date' => $request->input('lr_date') ?: now()->toDateString(),
            'source' => $request->input('source', 'Supplier Hub'),
            'destination' => $request->input('destination', 'Main Warehouse'),
            'packages_count' => $request->input('packages_count', 1),
            'weight_kg' => $request->input('weight_kg', 0),
            'freight_charges' => $request->input('freight_charges', 0),
            'status' => $request->input('status', 'IN_TRANSIT'),
            'master_details' => $request->input('master_details', []),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Transport entry saved.',
            'data' => $entry->load([...self::SHOWN, 'attachments']),
        ], 201);
    }

    public function show($id)
    {
        $entry = TransportEntry::with([...self::SHOWN, 'attachments'])->find($id);

        if (! $entry) {
            return response()->json([
                'success' => false,
                'message' => 'Transport entry not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $entry,
        ]);
    }

    public function update(Request $request, $id)
    {
        $entry = TransportEntry::find($id);

        if (! $entry) {
            return response()->json([
                'success' => false,
                'message' => 'Transport entry not found',
            ], 404);
        }

        $storeId = (int) $this->resolveStoreId($request, 1);
        ChangeLog::edit($entry, function () use ($entry, $request, $storeId) {
            $data = $this->formData($request, $entry);
            // The issue page can be opened again after the goods came in.
            if (($data['status'] ?? null) === 'issue_generated' && $entry->receipts()->exists()) {
                $data['status'] = 'receipt_generated';
            }
            $entry->update($data);
            TransportPapers::save($entry, $request, $storeId);
        });

        return response()->json([
            'success' => true,
            'message' => 'Transport entry saved.',
            'data' => $entry->load([...self::SHOWN, 'attachments']),
        ]);
    }

    public function destroy($id)
    {
        $entry = TransportEntry::find($id);

        if (! $entry) {
            return response()->json([
                'success' => false,
                'message' => 'Transport entry not found',
            ], 404);
        }

        $files = $entry->attachments()->pluck('file_path')->all();
        DB::transaction(fn () => $entry->delete());
        Storage::disk('local')->delete($files);

        return response()->json([
            'success' => true,
            'message' => 'Transport entry deleted.',
        ]);
    }

    private function formData(Request $request, TransportEntry $entry): array
    {
        $data = MasterFormData::prepare($request, $entry);
        foreach (['packages_count', 'weight_kg', 'freight_charges'] as $field) {
            if (array_key_exists($field, $data) && ($data[$field] === null || $data[$field] === '')) {
                $data[$field] = 0;
            }
        }
        foreach (['supplier_id' => 'suppliers', 'from_city_id' => 'system_configurations', 'receiving_city_id' => 'system_configurations'] as $key => $table) {
            $value = $data['master_details'][$key] ?? null;
            $query = StoreQuery::table($table)->where('id', $value);
            if ($table === 'system_configurations') {
                $query->where(fn ($q) => $q->whereIn('group', ['CITY', 'city'])->orWhereIn('group_name', ['CITY', 'city']));
            }
            if ($value && ! $query->exists()) {
                throw ValidationException::withMessages([$key => 'Select a valid record from this store.']);
            }
        }

        return $data;
    }

    public function nextLrNumber(Request $request)
    {
        $storeId = (int) $this->resolveStoreId($request, 1);
        $nextNo = DocumentNumberService::peek($storeId, 'LR');

        return response()->json([
            'success' => true,
            'data' => $nextNo,
            'next_lr_no' => $nextNo,
        ]);
    }

    /** Earlier entries with the same LR number, so Transport Entry can warn before a second one is saved. */
    public function duplicates(Request $request)
    {
        $lrNo = trim((string) ($request->input('lrNo') ?? $request->input('lr_no') ?? ''));
        if ($lrNo === '') {
            return response()->json(['success' => true, 'data' => []]);
        }
        $entries = TransportEntry::query()->where('lr_no', $lrNo)
            ->when($request->input('excludeId'), fn ($query, $id) => $query->whereKeyNot($id))
            ->orderByDesc('id')->limit(10)->get()
            ->map(fn (TransportEntry $entry) => [...$entry->toArray(), 'entered_by' => $entry->created_by]);

        return response()->json(['success' => true, 'data' => $entries->values()]);
    }

    public function storeAttachment(Request $request, $id)
    {
        $entry = TransportEntry::find($id);
        if (! $entry) {
            return response()->json(['success' => false, 'message' => 'Transport entry not found'], 404);
        }

        $uploadedFiles = $request->file('files');
        if (! $uploadedFiles) {
            return response()->json(['success' => false, 'message' => 'No attachment files provided'], 422);
        }
        $files = is_array($uploadedFiles) ? $uploadedFiles : [$uploadedFiles];

        $validator = Validator::make(['files' => $files], [
            'files.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation error', 'errors' => $validator->errors()], 422);
        }

        $saved = array_map(fn ($file) => $entry->attachments()->create([
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'file_type' => mb_substr((string) $request->input('file_type', 'Other'), 0, 50),
            'file_path' => Storage::disk('local')->putFile("transport-entries/{$entry->id}", $file),
            'mime' => $file->getMimeType(),
            'size' => (int) $file->getSize(),
        ]), array_values($files));

        return response()->json([
            'success' => true,
            'message' => count($saved) === 1 ? 'File added.' : count($saved).' files added.',
            'data' => $saved,
        ]);
    }

    public function downloadAttachment(int $attId)
    {
        $attachment = TransportEntryAttachment::findOrFail($attId);
        abort_unless(Storage::disk('local')->exists($attachment->file_path), 404, 'This file is not available.');

        return Storage::disk('local')->response($attachment->file_path, null, ['Content-Type' => $attachment->mime ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function destroyAttachment(int $attId)
    {
        $attachment = TransportEntryAttachment::findOrFail($attId);
        $attachment->delete();
        Storage::disk('local')->delete($attachment->file_path);

        return response()->json([
            'success' => true,
            'message' => 'File removed.',
        ]);
    }

    /** The saved issues, newest first (Transport Issue Search). */
    public function issues(Request $request)
    {
        $query = TransportIssue::with(['transportEntry' => fn ($q) => $q->with(self::SHOWN)]);
        ListSearch::apply($query, $request, [
            'issue_no' => 'issue_no', 'issue_date' => ListSearch::day('issue_date'), 'collected_by' => 'recipient_name', 'lr_no' => 'transportEntry.lr_no',
            'booking_office' => 'transportEntry.transport.name', 'status' => 'status',
            'supplier' => fn ($q, string $text) => $q->whereHas('transportEntry', fn ($entry) => $entry->where(fn ($either) => $this->whereSupplier($either, $text))),
        ], ['issue_no', 'collected_by', 'lr_no', 'booking_office', 'supplier']);
        $row = function (TransportIssue $issue): array {
            $entry = $issue->transportEntry;

            return ['id' => $issue->id, 'transport_entry_id' => $issue->transport_entry_id, 'issue_no' => $issue->issue_no, 'issue_date' => $issue->issue_date?->format('Y-m-d'),
                'collected_by' => $issue->recipient_name, 'status' => $issue->status, 'lr_no' => $entry?->lr_no, 'booking_office' => $entry?->transport?->name,
                'supplier' => $entry?->supplier?->name ?? $entry?->master_details['supplier_name'] ?? null, 'bundles' => $entry?->packages_count,
                'from_city' => $entry?->fromCity?->value ?? $entry?->fromCity?->config_value, 'receiving_city' => $entry?->receivingCity?->value ?? $entry?->receivingCity?->config_value,
                'receipt_no' => $entry?->receipts->last()?->receipt_no];
        };
        if ($request->boolean('all')) {
            [$items, $whole] = WholeList::read($query, $request, ['issue_date' => 'desc']);

            return response()->json(['success' => true, 'data' => collect($items)->map($row)->values(), ...$whole]);
        }
        $result = $this->paginationService->paginate($query, 'transport_issues', $request, [
            'default_sort' => 'id', 'default_order' => 'desc', 'tie_breaker' => 'id', 'allowed_sorts' => ['id', 'issue_no', 'issue_date'],
        ]);

        return response()->json([...$result, 'data' => collect($result['data'])->map($row)->values()]);
    }

    public function nextIssueNumber(Request $request)
    {
        $storeId = (int) $this->resolveStoreId($request, 1);
        $nextNo = DocumentNumberService::peek($storeId, 'ISSUE');

        return response()->json([
            'success' => true,
            'data' => $nextNo,
            'next_issue_no' => $nextNo,
        ]);
    }

    public function nextReceiptNumber(Request $request)
    {
        $storeId = (int) $this->resolveStoreId($request, 1);
        $nextNo = DocumentNumberService::peek($storeId, 'RCPT');

        return response()->json([
            'success' => true,
            'data' => $nextNo,
            'next_receipt_no' => $nextNo,
        ]);
    }
}
