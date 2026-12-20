<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A customer's special prices in the selected store. The counter reads them (the POS puts them on the bill when the
 * customer is picked); changing them is master-data work, like editing the customer.
 */
class CustomerPriceController extends Controller
{
    public function index(int $id): JsonResponse
    {
        $customer = Customer::findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->rows($customer)]);
    }

    /** Replaces the customer's whole list: rows not sent are removed. */
    public function update(Request $request, int $id): JsonResponse
    {
        $customer = Customer::findOrFail($id);
        $data = $request->validate([
            'prices' => 'present|array|max:2000',
            'prices.*.product_id' => 'required|integer',
            'prices.*.variant_id' => 'nullable|integer',
            'prices.*.price' => 'required|numeric|min:0|max:9999999999',
        ]);

        $rows = collect($data['prices'])->map(fn ($row) => [
            'product_id' => (int) $row['product_id'],
            'variant_id' => empty($row['variant_id']) ? null : (int) $row['variant_id'],
            'price' => round((float) $row['price'], 2),
        ]);
        $seen = [];
        foreach ($rows as $index => $row) {
            $key = $row['product_id'].':'.((int) $row['variant_id']);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["prices.$index.product_id" => 'This product is in the list twice. Keep one price for it.']);
            }
            $seen[$key] = true;
        }
        // The store scope hides other stores' products, so a product from elsewhere is not found here.
        $products = Product::whereKey($rows->pluck('product_id')->unique())->pluck('id')->flip();
        $variants = ProductVariant::whereKey($rows->pluck('variant_id')->filter()->unique())->pluck('product_id', 'id');
        foreach ($rows as $index => $row) {
            if (! $products->has($row['product_id'])) {
                throw ValidationException::withMessages(["prices.$index.product_id" => 'Select a product available in this store.']);
            }
            if ($row['variant_id'] && (int) $variants->get($row['variant_id']) !== $row['product_id']) {
                throw ValidationException::withMessages(["prices.$index.variant_id" => 'This variant does not belong to the selected product.']);
            }
        }

        $userId = $request->user()?->id;
        DB::transaction(function () use ($customer, $rows, $userId) {
            $existing = CustomerPrice::where('customer_id', $customer->id)->get()
                ->keyBy(fn (CustomerPrice $row) => $row->product_id.':'.((int) $row->variant_id));
            $kept = [];
            foreach ($rows as $row) {
                $key = $row['product_id'].':'.((int) $row['variant_id']);
                $kept[] = $key;
                $current = $existing->get($key);
                if ($current) {
                    if (abs((float) $current->price - $row['price']) > 0.004) {
                        $current->update(['price' => $row['price'], 'updated_by' => $userId]);
                    }
                } else {
                    CustomerPrice::create([...$row, 'customer_id' => $customer->id, 'created_by' => $userId, 'updated_by' => $userId]);
                }
            }
            // toBase(): an Eloquent collection's except() takes record ids, not these keys.
            $existing->toBase()->except($kept)->each->delete();
        });

        return response()->json(['success' => true, 'data' => $this->rows($customer), 'message' => 'Special prices saved.']);
    }

    private function rows(Customer $customer): array
    {
        return CustomerPrice::where('customer_id', $customer->id)
            ->with(['product:id,name,code,selling_price,mrp', 'variant:id,product_id,sku,selling_price,mrp'])
            ->get()
            ->sortBy(fn (CustomerPrice $row) => $row->product?->name)
            ->values()
            ->map(fn (CustomerPrice $row) => [
                'id' => $row->id,
                'product_id' => $row->product_id,
                'variant_id' => $row->variant_id,
                'product_name' => $row->product?->name,
                'product_code' => $row->product?->code,
                'variant_sku' => $row->variant?->sku,
                // What the product sells for without the special price.
                'list_price' => (float) collect([$row->variant?->selling_price, $row->product?->selling_price, $row->variant?->mrp, $row->product?->mrp])
                    ->first(fn ($price) => (float) $price > 0, 0),
                'price' => (float) $row->price,
            ])
            ->all();
    }
}
