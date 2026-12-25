<?php

namespace App\Http\Controllers\Api\V1\Masters;

use App\Http\Controllers\Controller;
use App\Http\Requests\Masters\StoreCategoryRequest;
use App\Models\Category;
use App\Services\Masters\SafeDelete;
use App\Support\ColumnFilters;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function __construct(private readonly PaginationService $paginationService) {}

    public function index(Request $request)
    {
        $query = Category::with('parent');

        // Search (global)
        if ($request->filled('search')) {
            $s = $request->input('search');
            $field = $request->input('field');
            $query->where(function ($q) use ($s, $field) {
                if ($field && $field !== 'all') {
                    $q->where($field, 'like', "%{$s}%");
                } else {
                    $q->where('name', 'like', "%{$s}%")
                        ->orWhere('code', 'like', "%{$s}%")
                        ->orWhere('description', 'like', "%{$s}%");
                }
            });
        }

        // Column-level filters (JSON array: [{field, operator, value}])
        ColumnFilters::apply($query, $request->input('column_filters'), ['code', 'name', 'description', 'is_active', 'parent_id']);

        // ?all=true — return everything (for dropdowns & export), capped for safety
        if ($request->boolean('all') || in_array($request->input('limit'), ['500', '1000', 500, 1000])) {
            [$items, $whole] = WholeList::read($query, $request, ['name' => 'asc']);

            return response()->json([
                'success' => true,
                'data' => $items,
                ...$whole,
            ]);
        }

        // Adaptive Server-Side Pagination
        $result = $this->paginationService->paginate($query, 'categories', $request, [
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'description', 'created_at'],
        ]);

        return response()->json($result);
    }

    public function show($id)
    {
        $category = Category::with(['parent', 'children'])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $category,
        ]);
    }

    public function store(StoreCategoryRequest $request)
    {
        $category = Category::create($request->only(['parent_id', 'name', 'code', 'description', 'is_active']));

        return response()->json([
            'success' => true,
            'message' => 'Category created successfully',
            'data' => $category,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $category = Category::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('categories', 'code')->where('store_id', $request->attributes->get('store_context_id'))->ignore($category)],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $category->update($request->only(['parent_id', 'name', 'code', 'description', 'is_active']));

        return response()->json([
            'success' => true,
            'message' => 'Category updated successfully',
            'data' => $category,
        ]);
    }

    public function destroy($id)
    {
        $category = Category::findOrFail($id);

        return response()->json(['success' => true, ...app(SafeDelete::class)->delete($category)]);
    }
}
