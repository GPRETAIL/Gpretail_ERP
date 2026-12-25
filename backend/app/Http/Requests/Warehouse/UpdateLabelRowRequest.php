<?php

namespace App\Http\Requests\Warehouse;

use Illuminate\Foundation\Http\FormRequest;

/** Warehouse > Barcode, "Update" on one row. */
class UpdateLabelRowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'directPurchaseItemId' => 'required_without:inventoryItemId|nullable|integer',
            'inventoryItemId' => 'nullable|integer',
            'jumpDetailIndex' => 'nullable|integer|min:0',
            'size' => 'nullable|string|max:100',
            'designNo' => 'nullable|string|max:100',
            ...array_fill_keys(['productId', 'brandId', 'colorId', 'styleId', 'materialId', 'patternId', 'sleeveId', 'fitId', 'typeId'], 'nullable|integer'),
            'mrp' => 'nullable|numeric|min:0',
            'discountPerc' => 'nullable|numeric|min:0|max:100',
        ];
    }

    public function messages(): array
    {
        return [
            'directPurchaseItemId.required_without' => 'Select a row to update.',
            'mrp.*' => 'Enter the MRP as an amount.',
            'discountPerc.*' => 'Enter a discount from 0 to 100.',
        ];
    }
}
