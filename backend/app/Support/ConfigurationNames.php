<?php

namespace App\Support;

use App\Models\SystemConfiguration;
use Illuminate\Database\Eloquent\Model;

/**
 * City, state, location, counter and the other Configuration entries are kept on a record as their number.
 * This adds their names to rows about to be sent to a list, report or export, with one lookup for all rows.
 */
class ConfigurationNames
{
    /**
     * @param  iterable<array-key, Model|array<string, mixed>>  $rows
     * @param  array<string, string>  $fields  the column holding the number => the name to add
     * @return list<Model|array<string, mixed>>
     */
    public static function fill(iterable $rows, array $fields): array
    {
        $rows = collect($rows)->values();
        // Older records may hold a typed name instead of a number: that is already the name.
        $ids = $rows->flatMap(fn ($row) => array_map(fn ($field) => $row[$field] ?? null, array_keys($fields)))
            ->filter(fn ($value) => ctype_digit((string) $value))->unique()->values();
        $names = $ids->isEmpty() ? collect() : SystemConfiguration::whereIn('id', $ids)->get(['id', 'value', 'config_value'])
            ->mapWithKeys(fn (SystemConfiguration $entry) => [(string) $entry->id => $entry->value ?? $entry->config_value]);

        return $rows->map(function ($row) use ($fields, $names) {
            foreach ($fields as $field => $name) {
                $value = (string) ($row[$field] ?? '');
                $row[$name] = $names[$value] ?? ($value === '' || ctype_digit($value) ? null : $value);
            }

            return $row;
        })->all();
    }
}
