<?php

namespace App\Http\Controllers\Api\V1\Masters;

use App\Http\Controllers\Concerns\ImportsMasterRows;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Services\Forms\MasterFormData;
use App\Services\Masters\SafeDelete;
use App\Services\Tenancy\StoreQuery;
use App\Support\ColumnFilters;
use App\Support\GroupAggregationService;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class BrandController extends Controller
{
    use ImportsMasterRows;

    public function __construct(
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    private function filteredQuery(Request $request)
    {
        $query = Brand::query();

        // FULLTEXT / Indexed Search
        if ($request->filled('search')) {
            $s = trim($request->input('search'));
            $field = $request->input('field');

            $field = $field === 'printing_name' ? 'master_details->printing_name' : $field;
            if ($field && in_array($field, ['name', 'code', 'master_details->printing_name'])) {
                $query->where($field, 'like', "%{$s}%");
            } else {
                $cleaned = preg_replace('/[+\-><()~*\"@]+/', ' ', $s);
                $terms = array_filter(explode(' ', trim($cleaned)));

                if (! empty($terms) && strlen($s) >= 3) {
                    $booleanQuery = '+'.implode('* +', $terms).'*';
                    $query->whereRaw('MATCH(name, code) AGAINST(? IN BOOLEAN MODE)', [$booleanQuery]);
                } else {
                    $query->where(function ($q) use ($s) {
                        $q->where('name', 'like', "{$s}%")
                            ->orWhere('code', 'like', "{$s}%");
                    });
                }
            }
        }

        // Column-level filters
        ColumnFilters::apply($query, $request->input('column_filters'), [
            'code', 'name', 'is_active',
            'printing_name' => 'master_details->printing_name', 'brand_type' => 'master_details->brand_type', 'discount_type' => 'master_details->discount_type',
            'min_margin' => 'master_details->min_margin', 'max_margin' => 'master_details->max_margin',
        ]);

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'brands', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        // ?all=true — for dropdowns & export
        if ($request->boolean('all') || in_array($request->input('limit'), ['500', '1000', 500, 1000])) {
            [$items, $whole] = WholeList::read($query, $request, ['name' => 'asc']);

            return response()->json([
                'success' => true,
                'data' => $items,
                ...$whole,
            ]);
        }

        // Adaptive Server-Side Pagination
        $result = $this->paginationService->paginate($query, 'brands', $request, [
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'created_at'],
        ]);

        return response()->json($result);
    }

    public function show($id)
    {
        $brand = Brand::findOrFail($id);

        return response()->json(['success' => true, 'data' => $brand]);
    }

    public function store(Request $request)
    {
        if (! $request->filled('code')) {
            $request->merge(['code' => Brand::pendingCode()]); // Becomes BR<id> once saved.
        }
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'code' => ['required', 'string', 'max:50', Rule::unique('brands', 'code')->where('store_id', $request->attributes->get('store_context_id'))],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $brand = Brand::create(MasterFormData::prepare($request, new Brand));
        Cache::forget(StoreQuery::cacheKey('brands_total_unfiltered_count'));

        return response()->json([
            'success' => true,
            'message' => 'Brand created successfully',
            'data' => $brand,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $brand = Brand::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('brands', 'code')->where('store_id', $request->attributes->get('store_context_id'))->ignore($brand)],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $brand->update(MasterFormData::prepare($request, $brand));

        return response()->json([
            'success' => true,
            'message' => 'Brand updated successfully',
            'data' => $brand,
        ]);
    }

    public function destroy($id)
    {
        $brand = Brand::findOrFail($id);
        $result = app(SafeDelete::class)->delete($brand);
        Cache::forget(StoreQuery::cacheKey('brands_total_unfiltered_count'));

        return response()->json(['success' => true, ...$result]);
    }
}
