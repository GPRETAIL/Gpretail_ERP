<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The column filters of a list page: ?column_filters=[{"field":...,"operator":...,"value":...}].
 * An operator means what it means in the table on screen (passesColumnFilter in filterableDataTableUtils.js):
 * capitals and spaces around a value do not count, and a row without a value is kept by "Does not contain" and
 * "Does not equal". "equals" is not one of the table's: it asks for the exact value of one Group By group.
 */
class ColumnFilters
{
    /** Names that older callers use. */
    private const OLD_NAMES = ['not_equals' => 'not_equal', 'starts' => 'begins_with', 'ends' => 'ends_with'];

    /**
     * Filters that cannot be read, columns that are not offered and unknown operators are left out.
     *
     * @param  mixed  $filters  the column_filters of the request
     * @param  array<int|string, string>  $columns  what may be filtered: a column, or the name in the request => its column
     * @param  list<string>|null  $operators  only these operators; null for all
     */
    public static function apply(EloquentBuilder|QueryBuilder $query, mixed $filters, array $columns, ?array $operators = null): void
    {
        $offered = [];
        foreach ($columns as $name => $column) {
            $offered[is_int($name) ? $column : $name] = $column;
        }
        $filters = is_string($filters) ? json_decode($filters, true) : null;
        foreach (is_array($filters) ? $filters : [] as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            [$field, $operator, $value] = [$filter['field'] ?? null, $filter['operator'] ?? 'contains', $filter['value'] ?? ''];
            if (! is_string($field) || ! isset($offered[$field]) || ! is_string($operator) || ! is_scalar($value)) {
                continue;
            }
            if ($operators === null || in_array($operator, $operators, true)) {
                self::narrow($query, $offered[$field], self::OLD_NAMES[$operator] ?? $operator, (string) $value);
            }
        }
    }

    private static function narrow(EloquentBuilder|QueryBuilder $query, string $column, string $operator, string $value): void
    {
        if ($operator === 'equals') {
            $query->where($column, $value);

            return;
        }
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        // As text, so that 0 in a number column is not taken for an empty value.
        $text = 'LOWER(TRIM('.$base->getGrammar()->wrap($column).'))';
        if ($operator === 'blank') {
            $query->where(fn ($q) => $q->whereNull($column)->orWhereRaw("{$text} = ''"));

            return;
        }
        if ($operator === 'not_blank') {
            $query->whereNotNull($column)->whereRaw("{$text} <> ''");

            return;
        }
        $typed = mb_strtolower(trim($value));
        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $typed);
        $pattern = match ($operator) {
            'contains', 'not_contains' => "%{$like}%",
            'equal', 'not_equal' => $like,
            'begins_with' => "{$like}%",
            'ends_with' => "%{$like}",
            default => null,
        };
        if ($typed === '' || $pattern === null) {
            return;
        }
        if (in_array($operator, ['not_contains', 'not_equal'], true)) {
            $query->where(fn ($q) => $q->whereNull($column)->orWhereRaw("{$text} NOT LIKE ? ESCAPE '!'", [$pattern]));
        } else {
            $query->whereNotNull($column)->whereRaw("{$text} LIKE ? ESCAPE '!'", [$pattern]);
        }
    }
}
