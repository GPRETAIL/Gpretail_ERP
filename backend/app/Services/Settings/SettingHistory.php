<?php

namespace App\Services\Settings;

use App\Models\Store;
use App\Services\Crm\CustomerAnalyser;
use App\Services\Hr\AttendanceService;
use App\Services\Inventory\StockAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Remembers who last changed each setting shown on Application Settings, and when. It keeps the setting's name, the
 * user and the time only, never a value, so keys and passwords cannot end up here. One row per setting and store.
 */
class SettingHistory
{
    /** Called whenever a store is saved, whichever screen did it. */
    public static function storeSaved(Store $store): void
    {
        // With the standard values filled in, a first save that keeps them is not a change. Sales, warehouse and backup
        // have theirs in the screens, so there the first save is marked instead (first_save).
        $standard = ['audit' => StockAuditService::DEFAULTS, 'attendance' => AttendanceService::SETTINGS];
        foreach (ApplicationSettings::STORE_COLUMNS as $area => $column) {
            if ($store->wasChanged($column)) {
                self::record((int) $store->id, $area, [...$standard[$area] ?? [], ...(array) $store->getOriginal($column)], [...$standard[$area] ?? [], ...(array) $store->getAttribute($column)]);
            }
        }
        if ($store->wasChanged('customer_group_rules')) {
            self::record((int) $store->id, 'crm',
                ['groups' => [...CustomerAnalyser::DEFAULTS, ...(array) $store->getOriginal('customer_group_rules')]], ['groups' => [...CustomerAnalyser::DEFAULTS, ...(array) $store->customer_group_rules]]);
        }
    }

    /**
     * Notes the settings of one area that differ between $before and $after. Work done without a signed-in user
     * (the backup schedule updating its own times) is not a change someone made, so it is left out.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function record(int $storeId, string $area, array $before, array $after): void
    {
        $user = auth()->user();
        if (! $user || ! $storeId) {
            return;
        }
        $rows = [];
        foreach (ApplicationSettings::KEYS[$area] as $key) {
            if (self::plain($before[$key] ?? null) !== self::plain($after[$key] ?? null)) {
                $rows[] = ['store_id' => $storeId, 'setting_key' => "$area.$key", 'user_id' => $user->id, 'user_name' => $user->name ?: $user->username,
                    'first_save' => ! isset($before[$key]), 'changed_at' => now()];
            }
        }
        if ($rows) {
            DB::table('setting_changes')->upsert($rows, ['store_id', 'setting_key'], ['user_id', 'user_name', 'first_save', 'changed_at']);
        }
    }

    /** @return array<string, array{by: ?string, at: string, first: bool}> */
    public static function forStore(int $storeId): array
    {
        return DB::table('setting_changes')->where('store_id', $storeId)->get()
            ->mapWithKeys(fn ($row) => [$row->setting_key => ['by' => $row->user_name, 'at' => Carbon::parse($row->changed_at)->toIso8601String(), 'first' => (bool) $row->first_save]])
            ->all();
    }

    /** One spelling for the same value: screens send 100, "100" and "100.00", or true and 1, for one setting. */
    private static function plain(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_filter(array_map(self::plain(...), $value), fn ($item) => $item !== null) ?: null;
        }
        if (is_bool($value) || in_array($value, ['true', 'false'], true)) {
            return $value === true || $value === 'true' ? '1' : '0';
        }

        return $value === null || $value === '' ? null : (is_numeric($value) ? (string) (float) $value : (string) $value);
    }
}
