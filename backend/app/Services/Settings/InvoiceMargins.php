<?php

namespace App\Services\Settings;

use App\Models\SystemConfiguration;
use Illuminate\Support\Facades\Schema;

/** The store's margins on the purchase rate (selling price and MRP) for AI-read purchase invoices: what the page starts with. SystemConfiguration is store-scoped. */
class InvoiceMargins
{
    public const DEFAULTS = ['selling_percent' => 25.0, 'mrp_percent' => 35.0];

    private const KEY = 'price_margins';

    public static function stored(): array
    {
        $saved = Schema::hasTable('system_configurations')
            ? json_decode((string) SystemConfiguration::where('group', 'invoice_ai')->where('key', self::KEY)->value('value'), true)
            : null;

        return array_map('floatval', array_merge(self::DEFAULTS, array_intersect_key(is_array($saved) ? $saved : [], self::DEFAULTS)));
    }

    /** The margins this invoice used become the store's default for the next one. */
    public static function save(mixed $input): array
    {
        $before = $margins = self::stored();
        if (! is_array($input)) {
            return $margins;
        }
        foreach (array_keys(self::DEFAULTS) as $key) {
            if (isset($input[$key]) && is_numeric($input[$key])) {
                $margins[$key] = round((float) $input[$key], 2);
            }
        }
        if (Schema::hasTable('system_configurations')) {
            $row = SystemConfiguration::updateOrCreate(['group' => 'invoice_ai', 'key' => self::KEY],
                ['config_key' => self::KEY, 'group_name' => 'invoice_ai', 'value' => json_encode($margins)]);
            SettingHistory::record((int) $row->store_id, 'invoice', $before, $margins);
        }

        return $margins;
    }
}
