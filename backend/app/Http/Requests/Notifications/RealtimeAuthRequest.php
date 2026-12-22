<?php

namespace App\Http\Requests\Notifications;

use App\Http\Requests\ApiFormRequest;

class RealtimeAuthRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'socket_id' => ['required', 'string', 'max:64', 'regex:/^\d+\.\d+$/'],
            'channel_name' => ['required_without:channel_names', 'string', 'max:100'],
            // Several channels of one connection in one request (company, own, and up to 20 stores).
            'channel_names' => ['sometimes', 'array', 'list', 'min:1', 'max:30'],
            'channel_names.*' => ['string', 'max:100'],
        ];
    }
}
