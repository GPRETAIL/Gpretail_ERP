<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\ApiFormRequest;
use Illuminate\Support\MessageBag;

class StoreCustomerRequest extends ApiFormRequest
{
    protected function errorBody(MessageBag $errors): array
    {
        return ['success' => false, 'errors' => $errors];
    }

    public function rules(): array
    {
        return [
            // An edit may send only what changed.
            'name' => ($this->isMethod('post') ? '' : 'sometimes|').'required|string|max:255',
            'phone' => 'nullable|string|max:50',
            'mobileNo' => 'nullable|string|max:50',
            'otherNumber' => 'nullable|string|max:50',
            'dateOfBirth' => 'nullable|date',
            'marriageDate' => 'nullable|date',
            'kidsBoy' => 'nullable|integer|min:0|max:99',
            'kidsGirl' => 'nullable|integer|min:0|max:99',
            'creditDays' => 'nullable|integer|min:0|max:9999',
            'creditAmount' => 'nullable|numeric|min:0|max:9999999999',
            'creditLimit' => 'nullable|numeric|min:0|max:9999999999',
        ];
    }
}
