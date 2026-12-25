<?php

namespace App\Services\Pos;

use App\Models\Customer;

/** The customer typed at the till (a name, a mobile number or both) instead of picked from the list. */
class PosCustomer
{
    /** The customer with this mobile number, else a new one. A number typed without a name is kept as the name. */
    public static function fromTyped(?string $name, ?string $mobile): ?int
    {
        $name = trim((string) $name);
        $mobile = trim((string) $mobile);
        if ($name === '' && $mobile === '') {
            return null;
        }
        $known = $mobile === '' ? collect() : Customer::where('phone', $mobile)->where('is_active', true)->orderBy('id')->get(['id', 'name']);
        // Two people can share one number (a family): the name decides, and a new name is a new customer.
        $match = $name === '' ? $known->first() : $known->first(fn (Customer $customer) => mb_strtolower(trim($customer->name)) === mb_strtolower($name));

        return $match?->id ?? Customer::create(['name' => $name ?: $mobile, 'phone' => $mobile ?: null, 'is_active' => true])->id;
    }
}
