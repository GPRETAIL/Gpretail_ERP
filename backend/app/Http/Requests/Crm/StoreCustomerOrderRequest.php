<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\ApiFormRequest;
use Illuminate\Support\MessageBag;

class StoreCustomerOrderRequest extends ApiFormRequest
{
    protected function errorBody(MessageBag $errors): array
    {
        return ['success' => false, 'message' => 'Validation error', 'errors' => $errors];
    }

    public function rules(): array
    {
        return [
            'items' => 'required|array|min:1',
            'items.*.productId' => 'required_without:items.*.product_id',
            'payments' => 'nullable|array',
            'communications' => 'nullable|array',
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one item.',
            'items.min' => 'Add at least one item.',
            'items.*.productId.required_without' => 'Choose a product for every item.',
        ];
    }
}
