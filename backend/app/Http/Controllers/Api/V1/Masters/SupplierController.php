<?php

namespace App\Http\Controllers\Api\V1\Masters;

use App\Http\Controllers\Concerns\ImportsMasterRows;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Services\Forms\MasterFormData;
use App\Services\Masters\SafeDelete;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use App\Support\ColumnFilters;
use App\Support\ConfigurationNames;
use App\Support\GroupAggregationService;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SupplierController extends Controller
{
    use ImportsMasterRows;

    public function __construct(
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    private function filteredQuery(Request $request)
    {
        // Pickers on new documents leave switched off records out; the list pages show them.
        $query = Supplier::query()->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true));

        // FULLTEXT / Indexed Search
        if ($request->filled('search')) {
            $s = trim($request->input('search'));
            $field = $request->input('field');

            if ($field && in_array($field, ['name', 'code', 'gstin', 'phone', 'email', 'company_name'])) {
                $query->where($field, 'like', "%{$s}%");
            } else {
                $cleaned = preg_replace('/[+\-><()~*\"@]+/', ' ', $s);
                $terms = array_filter(explode(' ', trim($cleaned)));

                if (! empty($terms) && strlen($s) >= 3) {
                    $booleanQuery = '+'.implode('* +', $terms).'*';
                    $query->whereRaw('MATCH(name, code, gstin, phone, email, company_name) AGAINST(? IN BOOLEAN MODE)', [$booleanQuery]);
                } else {
                    $query->where(function ($q) use ($s) {
                        $q->where('name', 'like', "{$s}%")
                            ->orWhere('code', 'like', "{$s}%")
                            ->orWhere('gstin', 'like', "{$s}%")
                            ->orWhere('phone', 'like', "{$s}%")
                            ->orWhere('email', 'like', "{$s}%")
                            ->orWhere('company_name', 'like', "{$s}%");
                    });
                }
            }
        }

        // Column filters
        ColumnFilters::apply($query, $request->input('column_filters'), ['code', 'name', 'gstin', 'phone', 'email', 'city', 'is_active']);

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'suppliers', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        // ?all=true — for dropdowns & export
        if ($request->boolean('all') || in_array($request->input('limit'), ['500', '1000', 500, 1000])) {
            [$items, $whole] = WholeList::read($query, $request, ['name' => 'asc']);

            return response()->json(['success' => true, 'data' => $this->withPlaces($items), ...$whole]);
        }

        // Adaptive Server-Side Pagination
        $result = $this->paginationService->paginate($query, 'suppliers', $request, [
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'gstin', 'phone', 'email', 'city', 'created_at'],
        ]);
        $result['data'] = $this->withPlaces($result['data']);

        return response()->json($result);
    }

    public function show($id)
    {
        $supplier = Supplier::findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->withPlaces([$supplier])[0]]);
    }

    /** City and state are kept as the number of a Configuration entry, or as the name that was typed or imported: this adds the names. */
    private function withPlaces(iterable $suppliers): array
    {
        $owed = $this->owed(collect($suppliers)->pluck('id')->all());
        $rows = collect($suppliers)->map(function (Supplier $supplier) use ($owed) {
            $row = ['current_balance' => $owed[$supplier->id] ?? 0.0] + $supplier->toArray();
            $row['city_id'] ??= $row['city'];
            $row['state_id'] ??= $row['state'];

            return $row;
        });

        return ConfigurationNames::fill($rows, ['city_id' => 'city_name', 'state_id' => 'state_name']);
    }

    /**
     * What the shop owes each supplier in its books today. Nothing writes the suppliers.current_balance column.
     *
     * @param  list<int>  $ids
     * @return array<int, float>
     */
    private function owed(array $ids): array
    {
        $accounts = StoreQuery::table('ledger_accounts')->where('party_type', 'supplier')->whereIn('party_id', $ids)->get(['id', 'party_id', 'opening_balance']);
        $moved = StoreQuery::table('voucher_lines')->whereIn('ledger_account_id', $accounts->pluck('id'))->where('voucher_date', '<=', BusinessDay::today())
            ->groupBy('ledger_account_id')->selectRaw('ledger_account_id, SUM(debit) - SUM(credit) as net')->pluck('net', 'ledger_account_id');

        return $accounts->groupBy('party_id')->map(fn ($rows) => round(-$rows->sum(fn ($account) => (float) $account->opening_balance + (float) ($moved[$account->id] ?? 0)), 2) + 0.0)->all();
    }

    /** The form sends its city as `city`, an import as `city_id`: both places are kept the same, and emptied together. */
    private function formData(Request $request, Supplier $supplier): array
    {
        foreach (['city' => 'city_id', 'state' => 'state_id'] as $form => $import) {
            if ($request->has($form) && ! $request->has($import)) {
                $request->merge([$import => $request->input($form)]);
            } elseif ($request->has($import) && ! $request->has($form)) {
                $request->merge([$form => $request->input($import)]);
            }
        }

        return MasterFormData::prepare($request, $supplier);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'code' => ['nullable', 'string', 'max:50', Rule::unique('suppliers', 'code')->where('store_id', $request->attributes->get('store_context_id'))],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $data = $this->formData($request, new Supplier); // A blank code is generated by the model.

        $supplier = Supplier::create($data);
        Cache::forget(StoreQuery::cacheKey('suppliers_total_unfiltered_count'));

        return response()->json([
            'success' => true,
            'message' => 'Supplier created successfully',
            'data' => $supplier,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $supplier = Supplier::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('suppliers', 'code')->where('store_id', $request->attributes->get('store_context_id'))->ignore($supplier)],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $supplier->update($this->formData($request, $supplier));

        return response()->json([
            'success' => true,
            'message' => 'Supplier updated successfully',
            'data' => $supplier,
        ]);
    }

    public function destroy($id)
    {
        $supplier = Supplier::findOrFail($id);
        $result = app(SafeDelete::class)->delete($supplier);
        Cache::forget(StoreQuery::cacheKey('suppliers_total_unfiltered_count'));

        return response()->json(['success' => true, ...$result]);
    }
}
