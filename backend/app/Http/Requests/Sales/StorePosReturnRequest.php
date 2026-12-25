<?php

namespace App\Http\Requests\Sales;

use App\Http\Requests\ApiFormRequest;
use Illuminate\Support\MessageBag;

class StorePosReturnRequest extends ApiFormRequest
{
    protected function errorBody(MessageBag $errors): array
    {
        return ['success' => false, 'message' => 'Validation error', 'errors' => $errors];
    }

    public function rules(): array
    {
        return [
            'customerName' => 'nullable|string|max:255',
            'customerMobile' => 'nullable|string|max:50',
            'items' => 'required|array|min:1',
            'items.*.productId' => 'required|exists:products,id',
            'items.*.qty' => 'required|numeric|min:0.01',
            'items.*.saleItemId' => 'nullable|integer|min:1', // The line of the bill, from source-bill.
            // How the customer is paid back. A credit note is a numbered note with a balance and an expiry.
            'refundMode' => 'nullable|in:CASH,CARD,UPI,CREDIT_NOTE',
        ];
    }
}
