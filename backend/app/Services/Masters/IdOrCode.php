<?php

namespace App\Services\Masters;

use Illuminate\Database\Eloquent\Builder;

/**
 * Finds a record by the id or the code in a web address. A code can be a number too ("12"), so the record with that id
 * comes first. Comparing the id with a text code would let the database read "7UP" as 7.
 */
class IdOrCode
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function match(Builder $query, int|string $value): Builder
    {
        $value = (string) $value;
        if ((string) (int) $value !== $value) {
            return $query->where('code', $value);
        }

        return $query->where(fn ($inner) => $inner->where('id', (int) $value)->orWhere('code', $value))
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [(int) $value]);
    }
}
