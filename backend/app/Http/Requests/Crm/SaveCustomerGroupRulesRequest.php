<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\ApiFormRequest;

class SaveCustomerGroupRulesRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $day = ['required', 'integer', 'max:3650'];

        return [
            'new_days' => [...$day, 'min:1'], 'attention_days' => [...$day, 'gte:new_days'], 'risk_days' => [...$day, 'gt:attention_days'], 'lost_days' => [...$day, 'gt:risk_days'],
            'loyal_bills' => ['required', 'integer', 'min:2', 'max:10000'], 'champion_bills' => ['required', 'integer', 'gt:loyal_bills', 'max:10000'],
            'champion_spend' => ['required', 'integer', 'min:0', 'max:999999999'],
        ];
    }

    public function messages(): array
    {
        return [
            'attention_days.gte' => 'Needs attention must be the same number of days as New, or more.',
            'risk_days.gt' => 'At risk must be more days than Needs attention.', 'lost_days.gt' => 'Lost must be more days than At risk.',
            'champion_bills.gt' => 'Champions must need more bills than Loyal.',
        ];
    }
}
