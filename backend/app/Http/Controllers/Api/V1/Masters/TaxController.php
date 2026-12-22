<?php

namespace App\Http\Controllers\Api\V1\Masters;

use App\Http\Controllers\Concerns\ImportsMasterRows;
use App\Http\Controllers\Controller;
use App\Models\Tax;
use App\Support\GroupAggregationService;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TaxController extends Controller
{
    use ImportsMasterRows;

    public function __construct(
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    private function filteredQuery(Request $request)
    {
        $query = Tax::with('slabs');

        if ($request->filled('search')) {
            $s = $request->input('search');
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                    ->orWhere('code', 'like', "%{$s}%");
            });
        }

        if ($request->filled('column_filters')) {
            $filters = json_decode($request->input('column_filters'), true) ?? [];
            $allowed = ['code', 'name', 'type', 'is_active'];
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
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'taxes', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        $formatTax = function ($t) {
            return [
                'id' => $t->id,
                'code' => $t->code,
                'tax_code' => $t->code,
                'name' => $t->name,
                'rate' => (float) $t->rate,
                'tax_percentage' => (float) $t->rate,
                'type' => $t->type ?: 'GST',
                'tax_type' => $t->type ?: 'GST',
                'cgst' => (float) ($t->cgst_rate ?? ($t->rate / 2)),
                'sgst' => (float) ($t->sgst_rate ?? ($t->rate / 2)),
                'igst' => (float) ($t->igst_rate ?? $t->rate),
                'cgst_rate' => (float) ($t->cgst_rate ?? ($t->rate / 2)),
                'sgst_rate' => (float) ($t->sgst_rate ?? ($t->rate / 2)),
                'igst_rate' => (float) ($t->igst_rate ?? $t->rate),
                'is_sales_tax' => (bool) $t->is_sales_tax,
                'is_purchase_tax' => (bool) $t->is_purchase_tax,
                'is_disabled' => ! $t->is_active,
                'is_active' => (bool) $t->is_active,
                'extra_fields' => array_replace($t->extra_fields ?? [], [
                    'cgst' => (float) ($t->cgst_rate ?? ($t->rate / 2)),
                    'sgst' => (float) ($t->sgst_rate ?? ($t->rate / 2)),
                ]),
                'company_id' => $t->store_id, 'created_by' => $t->created_by,
                'created_at' => $t->created_at,
                'updated_at' => $t->updated_at,
            ];
        };

        if ($request->boolean('all')) {
            [$items, $whole] = WholeList::read($query, $request, ['name' => 'asc']);
            $items = $items->map($formatTax);

            return response()->json(['success' => true, 'data' => $items, ...$whole]);
        }

        $result = $this->paginationService->paginate($query, 'taxes', $request, [
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'rate', 'created_at'],
        ]);

        $result['data'] = collect($result['data'])->map($formatTax)->values();

        return response()->json($result);
    }

    public function show($id)
    {
        $tax = Tax::with('slabs')
            ->where(fn ($q) => $q->where('id', $id)->orWhere('code', $id))
            ->firstOrFail();

        $rate = (float) $tax->rate;
        $data = [
            'id' => $tax->id,
            'code' => $tax->code,
            'tax_code' => $tax->code,
            'name' => $tax->name,
            'rate' => $rate,
            'tax_percentage' => $rate,
            'type' => $tax->type ?: 'GST',
            'tax_type' => $tax->type ?: 'GST',
            'cgst' => (float) ($tax->cgst_rate ?? ($rate / 2)),
            'sgst' => (float) ($tax->sgst_rate ?? ($rate / 2)),
            'igst' => (float) ($tax->igst_rate ?? $rate),
            'cgst_rate' => (float) ($tax->cgst_rate ?? ($rate / 2)),
            'sgst_rate' => (float) ($tax->sgst_rate ?? ($rate / 2)),
            'igst_rate' => (float) ($tax->igst_rate ?? $rate),
            'is_sales_tax' => (bool) $tax->is_sales_tax,
            'is_purchase_tax' => (bool) $tax->is_purchase_tax,
            'is_disabled' => ! $tax->is_active,
            'is_active' => (bool) $tax->is_active,
            'extra_fields' => array_replace($tax->extra_fields ?? [], [
                'cgst' => (float) ($tax->cgst_rate ?? ($rate / 2)),
                'sgst' => (float) ($tax->sgst_rate ?? ($rate / 2)),
            ]),
            'company_id' => $tax->store_id, 'created_by' => $tax->created_by,
        ];

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function store(Request $request)
    {
        $code = $request->input('code') ?: $request->input('taxCode') ?: $request->input('tax_code') ?: Tax::pendingCode(); // Becomes TAX<id> once saved.
        $storeScopeId = $this->resolveStoreId($request, 1);
        $validator = Validator::make(['code' => $code], [
            'code' => ['required', 'string', 'max:50', Rule::unique('taxes', 'code')->where('store_id', $storeScopeId)],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation error', 'errors' => $validator->errors()], 422);
        }
        $name = $request->input('name');
        $rate = $request->input('rate') ?? $request->input('taxPercentage') ?? $request->input('tax_percentage') ?? 0;
        $type = $request->input('type') ?: $request->input('taxCharges') ?: $request->input('tax_type') ?: 'GST';
        $isActive = $request->has('is_disabled') ? ! $request->boolean('is_disabled') : ($request->has('isDisabled') ? ! $request->boolean('isDisabled') : $request->boolean('is_active', true));

        $cgst = (float) ($request->input('cgst_rate') ?? $request->input('cgst') ?? $request->input('extra_fields.cgst') ?? ($rate / 2));
        $sgst = (float) ($request->input('sgst_rate') ?? $request->input('sgst') ?? $request->input('extra_fields.sgst') ?? ($rate / 2));
        $igst = (float) ($request->input('igst_rate') ?? $request->input('igst') ?? $rate);

        $tax = Tax::create([
            'code' => $code,
            'name' => $name,
            'rate' => $rate,
            'type' => $type,
            'cgst_rate' => $cgst,
            'sgst_rate' => $sgst,
            'igst_rate' => $igst,
            'is_sales_tax' => $request->boolean('is_sales_tax', true),
            'is_purchase_tax' => $request->boolean('is_purchase_tax', true),
            'extra_fields' => $request->input('extra_fields', []),
            'is_active' => $isActive,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Tax created successfully',
            'data' => $tax,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $tax = Tax::where(fn ($q) => $q->where('id', $id)->orWhere('code', $id))
            ->firstOrFail();

        $data = [];
        if ($request->filled('name')) {
            $data['name'] = $request->input('name');
        }
        if ($request->filled('code') || $request->filled('taxCode')) {
            $data['code'] = $request->input('code') ?: $request->input('taxCode');
        }
        if ($request->has('rate') || $request->has('taxPercentage')) {
            $data['rate'] = $request->input('rate') ?? $request->input('taxPercentage');
        }
        if ($request->has('type') || $request->has('taxCharges') || $request->has('tax_type')) {
            $data['type'] = $request->input('type') ?: $request->input('taxCharges') ?: $request->input('tax_type');
        }

        if (isset($data['rate'])) {
            $r = (float) $data['rate'];
            $data['cgst_rate'] = (float) ($request->input('cgst_rate') ?? $request->input('cgst') ?? $request->input('extra_fields.cgst') ?? ($r / 2));
            $data['sgst_rate'] = (float) ($request->input('sgst_rate') ?? $request->input('sgst') ?? $request->input('extra_fields.sgst') ?? ($r / 2));
            $data['igst_rate'] = (float) ($request->input('igst_rate') ?? $request->input('igst') ?? $r);
        }

        if ($request->has('is_disabled') || $request->has('isDisabled')) {
            $disabled = $request->has('is_disabled') ? $request->boolean('is_disabled') : $request->boolean('isDisabled');
            $data['is_active'] = ! $disabled;
        } elseif ($request->has('is_active')) {
            $data['is_active'] = $request->boolean('is_active');
        }

        foreach (['is_sales_tax', 'is_purchase_tax', 'extra_fields'] as $field) {
            if ($request->has($field)) {
                $data[$field] = $field === 'extra_fields' ? $request->input($field) : $request->boolean($field);
            }
        }
        $tax->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Tax updated successfully',
            'data' => $tax,
        ]);
    }

    public function destroy($id)
    {
        $tax = Tax::where(fn ($q) => $q->where('id', $id)->orWhere('code', $id))
            ->firstOrFail();

        $tax->delete();

        return response()->json([
            'success' => true,
            'message' => 'Tax deleted successfully',
        ]);
    }
}
