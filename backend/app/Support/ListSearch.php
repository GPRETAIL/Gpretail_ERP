<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * The search box of a list page: ?search=, and ?field= for the column chosen beside it ("All Fields" sends none).
 * A column of the page is given as the database columns behind it ("supplier.name" is the name of the related
 * supplier), or as a function that adds its own condition.
 */
class ListSearch
{
    /**
     * @param  array<string, string|list<string>|Closure(Builder<Model>, string): void>  $columns
     * @param  list<string>  $any  the columns searched when no single one is chosen
     */
    public static function apply(Builder $query, Request $request, array $columns, array $any): void
    {
        $text = trim((string) $request->input('search'));
        if ($text === '') {
            return;
        }
        $field = $request->input('field');
        $chosen = is_string($field) && isset($columns[$field]) ? [$field] : $any;
        $query->where(function (Builder $either) use ($columns, $chosen, $text): void {
            foreach ($chosen as $name) {
                if ($columns[$name] instanceof Closure) {
                    $either->orWhere(fn (Builder $q) => $columns[$name]($q, $text));

                    continue;
                }
                foreach ((array) $columns[$name] as $column) {
                    $at = strrpos($column, '.');
                    if ($at === false) {
                        $either->orWhere($either->qualifyColumn($column), 'like', "%{$text}%");
                    } else {
                        $either->orWhereHas(substr($column, 0, $at), fn (Builder $q) => $q->where($q->qualifyColumn(substr($column, $at + 1)), 'like', "%{$text}%"));
                    }
                }
            }
        });
    }

    /** A date column, searched by day: the page sends the day chosen in its calendar. */
    public static function day(string $column): Closure
    {
        return function (Builder $query, string $text) use ($column): void {
            $day = ImportDate::from($text);
            $day ? $query->whereDate($query->qualifyColumn($column), $day) : $query->whereRaw('1 = 0');
        };
    }

    /** A saved-at time, searched by the day it fell on in India. */
    public static function savedOn(string $column): Closure
    {
        return function (Builder $query, string $text) use ($column): void {
            $day = ImportDate::from($text);
            $day ? $query->whereBetween($query->qualifyColumn($column), BusinessDay::range($day)) : $query->whereRaw('1 = 0');
        };
    }
}
