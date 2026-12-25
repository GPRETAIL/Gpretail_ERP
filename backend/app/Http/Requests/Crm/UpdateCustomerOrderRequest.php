<?php

namespace App\Http\Requests\Crm;

class UpdateCustomerOrderRequest extends StoreCustomerOrderRequest
{
    /** An edit may leave the items out; when they are sent, they follow the same rules as a new order. */
    public function rules(): array
    {
        return ['items' => 'sometimes|array|min:1', ...array_slice(parent::rules(), 1)];
    }
}
