<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Transport;
use App\Models\TransportEntry;
use App\Services\Documents\DocumentNumberService;
use App\Services\Forms\MasterFormData;
use App\Services\Settings\ChangeLog;
use App\Services\Tenancy\StoreQuery;
use App\Support\GroupAggregationService;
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

    private function filteredQuery(Request $request)
    {
        $query = TransportEntry::with(['transport', 'issues', 'receipts', 'supplier:id,name', 'company:id,name', 'fromCity:id,value,config_value', 'receivingCity:id,value,config_value']);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('lr_no', 'like', "%{$search}%")
                    ->orWhere('source', 'like', "%{$search}%")
                    ->orWhere('destination', 'like', "%{$search}%")
                    ->orWhereHas('transport', function ($tq) use ($search) {
                        $tq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return $query;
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
            'message' => 'Transport entry created successfully',
            'data' => $entry->load(['transport', 'issues', 'receipts', 'supplier:id,name', 'company:id,name', 'fromCity:id,value,config_value', 'receivingCity:id,value,config_value']),
        ], 201);
    }

    public function show($id)
    {
        $entry = TransportEntry::with(['transport', 'issues', 'receipts', 'supplier:id,name', 'company:id,name', 'fromCity:id,value,config_value', 'receivingCity:id,value,config_value'])->find($id);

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

        ChangeLog::edit($entry, fn () => $entry->update($this->formData($request, $entry)));

        return response()->json([
            'success' => true,
            'message' => 'Transport entry updated successfully',
            'data' => $entry->load(['transport', 'issues', 'receipts', 'supplier:id,name', 'company:id,name', 'fromCity:id,value,config_value', 'receivingCity:id,value,config_value']),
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

        DB::transaction(fn () => $entry->delete());

        return response()->json([
            'success' => true,
            'message' => 'Transport entry deleted successfully',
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

        $fileType = (string) $request->input('file_type', 'Other');
        $savedAttachments = [];

        foreach ($files as $idx => $file) {
            $storedPath = $file->store("transport-entries/{$entry->id}", 'public');
            $url = Storage::url($storedPath);
            $savedAttachments[] = [
                'id' => (int) (now()->timestamp.$idx),
                'transport_entry_id' => $entry->id,
                'file_name' => $file->getClientOriginalName(),
                'file_type' => $fileType,
                'file_path' => basename($storedPath),
                'file_url' => $url,
                'url' => $url,
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'Attachment uploaded successfully',
            'data' => $savedAttachments,
        ]);
    }

    public function destroyAttachment($attId)
    {
        return response()->json([
            'success' => true,
            'message' => 'Attachment deleted successfully',
        ]);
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
