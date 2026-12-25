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
            'stock_location' => $this->input('stock_location') ?? $this->input('stockLocation'),
            'ship_to_store_id' => $this->input('ship_to_store_id') ?? $this->input('shipToCompanyId') ?: null,
            'agent_id' => $this->input('agent_id') ?? $this->input('agentId') ?: null,
            'transport_id' => $this->input('transport_id') ?? $this->input('transportId') ?: null,
            'tax_id' => $this->input('tax_id') ?? $this->input('taxId') ?: null,
            'lr_no' => $this->input('lr_no') ?? $this->input('lrNo'),
            'lr_date' => $this->input('lr_date') ?? $this->input('lrDate') ?: null,
            'packing_price' => $this->input('packing_price') ?? $this->input('packingPrice') ?: 0,
            'items' => array_map(function ($item) use ($barcodes) {
                if (! is_array($item)) {
                    return $item;
                }
                $item = [...$item, 'discount_perc' => $item['discount_perc'] ?? $item['discountPerc'] ?? null,
                    'tax_perc' => $item['tax_perc'] ?? $item['taxPerc'] ?? null, 'tax_amount' => $item['tax_amount'] ?? $item['taxAmount'] ?? null];
                if (empty($item['barcodeId'])) {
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
            'type' => 'nullable|string|max:50',
            'mode' => 'nullable|string|max:20',
            'stock_location' => 'nullable|string|max:255',
            'ship_to_store_id' => 'nullable|exists:stores,id',
            'agent_id' => 'nullable|exists:agents,id',
            'transport_id' => 'nullable|exists:transports,id',
            'tax_id' => 'nullable|exists:taxes,id',
            'lr_no' => 'nullable|string|max:100',
            'lr_date' => 'nullable|date',
            'packing_price' => 'nullable|numeric|min:0',
            'items' => 'required|array|min:1',
            'items.*.barcodeId' => 'nullable|exists:barcodes,id',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.rate' => 'nullable|numeric|min:0',
            'items.*.discount_perc' => 'nullable|numeric|min:0|max:100',
            'items.*.tax_perc' => 'nullable|numeric|min:0|max:100',
            'items.*.tax_amount' => 'nullable|numeric|min:0',
        ];
    }
}
