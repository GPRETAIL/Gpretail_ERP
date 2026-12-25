<?php

namespace App\Support;

use App\Models\User;
use App\Services\Tenancy\BusinessPermissions;
use Illuminate\Http\JsonResponse;

/** What the shop paid and its margin limits, taken out of a reply to someone whose role may not see costs. */
class CostFields
{
    private const KEYS = ['cost' => true, 'cost_price' => true, 'margin_min' => true, 'margin_max' => true];

    public static function hide(mixed $response, ?User $user): mixed
    {
        if (! $response instanceof JsonResponse || ! $user || app(BusinessPermissions::class)->allows($user, 'costs.view')) {
            return $response;
        }

        return $response->setData(self::strip($response->getData()));
    }

    private static function strip(mixed $data): mixed
    {
        if (is_array($data)) {
            return array_map(self::strip(...), $data);
        }
        if (is_object($data)) {
            foreach (get_object_vars($data) as $key => $value) {
                if (isset(self::KEYS[$key])) {
                    unset($data->{$key});
                } elseif (is_array($value) || is_object($value)) {
                    $data->{$key} = self::strip($value);
                }
            }
        }

        return $data;
    }
}
