<?php

namespace App\Http\Controllers\Api\V1\Masters;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Tax;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Services: work a shop charges for (stitching, alteration, repair) that has no stock. Each is a product marked
 * is_service, so bills, returns and GST reports treat it like any item; stock is never taken out or put back.
 */
class ServiceController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search', ''));
        $rows = Product::with('tax:id,name,rate,type')->where('is_service', true)
            ->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
            ->orderBy('name')->limit(min(2000, max(1, (int) $request->input('limit', 500))))->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn (Product $p) => $this->row($p))->values()]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        return DB::transaction(function () use ($data) {
            $service = Product::create([...$data, 'code' => $data['code'] ?: $this->nextCode(), 'is_service' => true, 'unit' => 'NOS',
                'selling_mode' => 'PIECE', 'cost_price' => 0, 'mrp' => $data['selling_price'], 'min_stock' => 0, 'max_stock' => 0]);

            return response()->json(['success' => true, 'message' => 'Service added.', 'data' => $this->row($service->load('tax'))], 201);
        });
    }

    public function update(Request $request, int $id)
    {
        $service = Product::where('is_service', true)->findOrFail($id);
        $data = $this->validated($request, $service);
        $service->update([...$data, 'code' => $data['code'] ?: $service->code, 'mrp' => $data['selling_price']]);

        return response()->json(['success' => true, 'message' => 'Service saved.', 'data' => $this->row($service->fresh('tax'))]);
    }

    public function destroy(int $id)
    {
        $service = Product::where('is_service', true)->findOrFail($id);
        // Billed services stay on old bills and GST reports, so they are switched off rather than deleted.
        if (DB::table('pos_sale_items')->where('product_id', $service->id)->exists()) {
            $service->update(['is_active' => false]);

            return response()->json(['success' => true, 'message' => 'This service is on past bills, so it was switched off instead of deleted.']);
        }
        $service->delete();

        return response()->json(['success' => true, 'message' => 'Service deleted.']);
    }

    private function validated(Request $request, ?Product $existing = null): array
    {
        $storeId = (int) $request->attributes->get('store_context_id');
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'code' => ['nullable', 'string', 'max:50', Rule::unique('products', 'code')->where('company_id', $storeId)->ignore($existing?->id)],
            'selling_price' => 'required|numeric|min:0|max:9999999999',
            'tax_id' => ['nullable', 'integer', Rule::exists('taxes', 'id')],
            'hsn_code' => 'nullable|string|max:50',
            'description' => 'nullable|string|max:1000',
            'is_active' => 'sometimes|boolean',
        ], [
            'code.unique' => 'Another item in this store already uses this code.',
            'tax_id.exists' => 'Select a tax from the list.',
        ]);
        if (! empty($data['tax_id']) && ! Tax::whereKey($data['tax_id'])->exists()) {
            abort(422, 'Select a tax from the list.');
        }

        return [...$data, 'code' => trim((string) ($data['code'] ?? '')), 'sales_tax_id' => $data['tax_id'] ?? null];
    }

    private function nextCode(): string
    {
        $last = Product::where('is_service', true)->where('code', 'like', 'SRV-%')->pluck('code')
            ->map(fn ($code) => (int) substr($code, 4))->max() ?? 0;

        return sprintf('SRV-%04d', $last + 1);
    }

    private function row(Product $p): array
    {
        $rate = (float) ($p->tax?->rateForPrice((float) $p->selling_price) ?? 0);

        return ['id' => $p->id, 'name' => $p->name, 'code' => $p->code, 'selling_price' => (float) $p->selling_price,
            'tax_id' => $p->tax_id, 'tax_name' => $p->tax?->name, 'tax_rate' => $rate, 'tax_type' => $p->tax?->type,
            'hsn_code' => $p->hsn_code, 'description' => $p->description, 'is_active' => (bool) $p->is_active, 'is_service' => true];
    }
}
