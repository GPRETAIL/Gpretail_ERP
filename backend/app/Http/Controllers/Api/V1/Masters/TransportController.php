<?php

namespace App\Http\Controllers\Api\V1\Masters;

use App\Http\Controllers\Concerns\ImportsMasterRows;
use App\Http\Controllers\Controller;
use App\Models\Transport;
use App\Services\Forms\MasterFormData;
use App\Services\Masters\SafeDelete;
use App\Support\GroupAggregationService;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TransportController extends Controller
{
    use ImportsMasterRows;

    public function __construct(
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    private function filteredQuery(Request $request)
    {
        // Pickers on new documents leave switched off records out; the list pages show them.
        $query = Transport::query()->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true));

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('vehicle_no', 'like', "%{$search}%");
            });
        }

        if ($request->filled('column_filters')) {
            $filters = json_decode($request->input('column_filters'), true) ?? [];
            $allowed = ['code', 'name', 'phone', 'vehicle_no', 'is_active'];
            foreach ($filters as $filter) {
                $col = $filter['field'] ?? null;
                $op = $filter['operator'] ?? 'contains';
                $val = $filter['value'] ?? '';
                if (! $col || ! in_array($col, $allowed)) {
                    continue;
                }
                match ($op) {
                    'equals' => $query->where($col, $val),
                    'not_equals' => $query->where($col, '!=', $val),
                    'starts' => $query->where($col, 'like', "{$val}%"),
                    'ends' => $query->where($col, 'like', "%{$val}"),
                    'blank' => $query->where(fn ($q) => $q->whereNull($col)->orWhere($col, '')),
                    'not_blank' => $query->whereNotNull($col)->where($col, '!=', ''),
                    default => $query->where($col, 'like', "%{$val}%"),
                };
            }
        }

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'transports', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        if ($request->boolean('all') || $request->input('limit') == 500 || $request->input('limit') == 1000) {
            [$items, $whole] = WholeList::read($query, $request, ['name' => 'asc']);

            return response()->json([
                'success' => true,
                'data' => $items,
                ...$whole,
            ]);
        }

        $result = $this->paginationService->paginate($query, 'transports', $request, [
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'phone', 'vehicle_no', 'created_at'],
        ]);

        return response()->json($result);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'code' => ['nullable', 'string', 'max:50', Rule::unique('transports', 'code')->where('store_id', $request->attributes->get('store_context_id'))],
            'phone' => 'nullable|string|max:50',
            'vehicle_no' => 'nullable|string|max:50',
            'contact_person' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $code = $request->input('code') ?: Transport::pendingCode(); // Becomes TRP<id> once saved.

        $data = MasterFormData::prepare($request, new Transport);
        $data['code'] = $code;
        $transport = Transport::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Transport created successfully',
            'data' => $transport,
        ], 201);
    }

    public function show($id)
    {
        $transport = Transport::find($id);

        if (! $transport) {
            return response()->json([
                'success' => false,
                'message' => 'Transport not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $transport,
        ]);
    }

    public function update(Request $request, $id)
    {
        $transport = Transport::find($id);

        if (! $transport) {
            return response()->json([
                'success' => false,
                'message' => 'Transport not found',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('transports', 'code')->where('store_id', $request->attributes->get('store_context_id'))->ignore($transport)],
            'phone' => 'nullable|string|max:50',
            'vehicle_no' => 'nullable|string|max:50',
            'contact_person' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $transport->update(MasterFormData::prepare($request, $transport));

        return response()->json([
            'success' => true,
            'message' => 'Transport updated successfully',
            'data' => $transport,
        ]);
    }

    public function destroy($id)
    {
        $transport = Transport::find($id);

        if (! $transport) {
            return response()->json([
                'success' => false,
                'message' => 'Transport not found',
            ], 404);
        }

        return response()->json(['success' => true, ...app(SafeDelete::class)->delete($transport)]);
    }
}
