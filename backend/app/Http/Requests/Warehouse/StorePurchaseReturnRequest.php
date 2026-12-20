<?php

namespace App\Http\Requests\Warehouse;

use App\Http\Requests\ApiFormRequest;
use App\Models\Barcode;
use Illuminate\Support\MessageBag;

class StorePurchaseReturnRequest extends ApiFormRequest
{
    protected function errorBody(MessageBag $errors): array
    {
        return ['success' => false, 'message' => 'Validation error', 'errors' => $errors];
    }

    /**
     * The Purchase Return screen sends each line by barcode (barcodeId, returnQty, rate) and the header in
     * camelCase. Turn that into product lines so both it and older callers are checked by the same rules.
     */
    protected function prepareForValidation(): void
    {
        $items = $this->input('items');
        if (! is_array($items)) {
            return;
        }
        $barcodes = Barcode::query()->whereIn('id', collect($items)->pluck('barcodeId')->filter()->all())->get()->keyBy('id');
        $this->merge([
            'supplier_id' => $this->input('supplier_id') ?? $this->input('supplierId'),
            'return_date' => $this->input('return_date') ?? $this->input('returnDate'),
            'reason' => $this->input('reason') ?? $this->input('remarks'),
            'items' => array_map(function ($item) use ($barcodes) {
                if (! is_array($item) || empty($item['barcodeId'])) {
                    return $item;
                }
                $barcode = $barcodes->get((int) $item['barcodeId']);

                return [...$item, 'barcode_id' => $barcode?->id, 'product_id' => $item['product_id'] ?? $barcode?->product_id,
                    'variant_id' => $item['variant_id'] ?? $barcode?->variant_id, 'quantity' => $item['quantity'] ?? $item['returnQty'] ?? null];
            }, $items),
        ]);
    }

    public function rules(): array
    {
        return [
            'supplier_id' => 'nullable|exists:suppliers,id',
            'return_date' => 'nullable|date',
            'items' => 'required|array|min:1',
            'items.*.barcodeId' => 'nullable|exists:barcodes,id',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
        ];
    }
}
