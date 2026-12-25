<?php

namespace App\Support;

use App\Services\Tenancy\StoreQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One row of an uploaded file, made ready for the save that the form uses. People type "Erode", "1,25,000.50" and
 * 31-03-2026; the form sends a record number, a plain number and 2026-03-31. A cell that cannot be read refuses the
 * row. It is never guessed, and a missing master is never created.
 */
class ImportRow
{
    /**
     * Columns that keep the number of another record, and where its name or code is looked up: a table, or
     * "configuration:", "attribute:" or "hr:" with the type. These are the same lists the forms choose from.
     */
    private const LOOKUPS = [
        'items' => ['product_id' => 'products', 'brand_id' => 'brands', 'size_id' => 'sizes', 'type_id' => 'attribute:type',
            'style_id' => 'attribute:style', 'color_id' => 'attribute:colour', 'pattern_id' => 'attribute:pattern',
            'material_id' => 'attribute:material', 'fit_id' => 'attribute:fit', 'sleeve_id' => 'attribute:sleeve'],
        'products' => ['product_group_id' => 'attribute:productgroups', 'brand_id' => 'brands', 'sales_tax_id' => 'taxes',
            'purchase_tax_id' => 'taxes', 'size_group_id' => 'size_groups'],
        'suppliers' => ['city_id' => 'configuration:city', 'state_id' => 'configuration:state', 'transport_id' => 'transports',
            'supplier_group_id' => 'configuration:supplier_group', 'buyer_group_id' => 'configuration:buyer_group',
            'delivery_location_id' => 'configuration:delivery_location', 'msme_group_id' => 'configuration:tds_group',
            'agent_id' => 'configuration:vendor', 'bank_id' => 'configuration:bank'],
        'transports' => ['city_id' => 'configuration:city', 'state_id' => 'configuration:state', 'bank_id' => 'configuration:bank',
            'tax_id' => 'taxes'],
        'agents' => ['agent_type_id' => 'configuration:agent_type', 'city_id' => 'configuration:city',
            'state_id' => 'configuration:state', 'bank_id' => 'configuration:bank', 'tax_id' => 'taxes'],
        'employees' => ['department_id' => 'hr:department', 'section_id' => 'hr:section', 'floor_id' => 'hr:floor',
            'salary_structure_id' => 'hr:salary_structure', 'working_hour_id' => 'hr:working_hour',
            'designation_id' => 'hr_designations', 'manager_designation_id' => 'hr_designations',
            'working_location_id' => 'configuration:location', 'bank_id' => 'configuration:bank',
            'curr_city_id' => 'configuration:city', 'curr_state_id' => 'configuration:state',
            'perm_city_id' => 'configuration:city', 'perm_state_id' => 'configuration:state'],
        'customers' => ['customer_category_id' => 'configuration:customer_category', 'city_id' => 'configuration:city',
            'district_id' => 'configuration:district', 'state_id' => 'configuration:state', 'country_id' => 'configuration:country'],
        'customer_orders' => ['cityId' => 'configuration:city', 'locationId' => 'configuration:location',
            'counterId' => 'configuration:counter', 'supplierId' => 'suppliers', 'receivedById' => 'employees'],
        // The extra columns of a Configuration type (extra_data).
        'configurations' => ['location_id' => 'configuration:location', 'bank_id' => 'configuration:bank',
            'city_id' => 'configuration:city', 'state_id' => 'configuration:state', 'default_vendor_id' => 'configuration:vendor',
            'additional_charge_id' => 'configuration:additional_charges', 'tax_id' => 'taxes',
            'product_group_id' => 'attribute:productgroups'],
    ];

    private const DATES = [
        'suppliers' => ['added_on', 'removed_on'],
        'employees' => ['date_of_birth', 'date_of_joining', 'hold_salary_date', 'pf_eligible_date', 'esi_eligible_date',
            'marriage_date', 'license_issue_date', 'license_expiry', 'passport_expiry'],
        'customers' => ['date_of_birth', 'marriage_date'],
        'customer_orders' => ['orderDate', 'deliveryDate'],
        'configurations' => ['date_from', 'date_to'],
    ];

    /** Customer orders are not here: CustomerOrderController::bulk() reads its own amounts. */
    private const NUMBERS = [
        'brands' => ['min_margin', 'max_margin', 'discount_value'],
        'items' => ['reorder_min', 'reorder_max', 'auto_po_min', 'auto_po_max', 'stock_age', 'po_days', 'pur_rate',
            'dealer_price', 'sale_rate', 'mrp', 'bill_rate', 'min_rate'],
        'products' => ['discount_mode_value', 'margin_min', 'margin_max', 'cess_value', 'cost_price', 'selling_price', 'mrp',
            'min_stock', 'max_stock', 'pack_size'],
        'suppliers' => ['min_discount_pct', 'interest_days', 'cash_discount_days', 'cash_discount_pct', 'margin_min',
            'margin_max', 'payment_credit_days', 'sold_percentage', 'auto_po_limit', 'limit_amount'],
        'transports' => ['price', 'loading_per_box', 'loading_per_bundle'],
        'agents' => ['commission_amt', 'commission_pct'],
        'taxes' => ['tax_percentage'],
        'employees' => ['gross_pay', 'incentive_pct', 'notice_days', 'expected_salary'],
        'customers' => ['kids_boy', 'kids_girl', 'credit_days', 'credit_amount', 'credit_limit'],
        'attributes' => ['incentive_value', 'bill_value_above', 'gift_voucher_percentage', 'gift_voucher_value',
            'coupon_valid_after_days', 'coupon_expiry_days', 'deadstock_age'],
        'configurations' => ['franchise_margin', 'reward_point', 'bill_discount', 'on_basic_cost_percent', 'charges'],
    ];

    /** @var array<string, int> words of this file that were already found, so that 5,000 rows do not look up one city 5,000 times */
    private array $found = [];

    public function __construct(private readonly string $resource) {}

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function read(array $row): array
    {
        if (is_array($row['extra_data'] ?? null)) {
            $row['extra_data'] = $this->read($row['extra_data']);
        }
        foreach ($row as $field => $cell) {
            $field = (string) $field;
            if ($cell === null || $cell === '' || ! is_scalar($cell) || is_bool($cell)) {
                continue;
            }
            $source = self::LOOKUPS[$this->resource][$field] ?? null;
            $row[$field] = match (true) {
                $source !== null => $this->recordId($source, $field, trim((string) $cell)),
                in_array($field, self::DATES[$this->resource] ?? [], true) => ImportDate::from($cell)
                    ?? $this->refuse($field, "\"$cell\" is not a date. Type it like 31-03-2026."),
                in_array($field, self::NUMBERS[$this->resource] ?? [], true) => ImportNumber::from($this->withoutPercentSign($field, $cell))
                    ?? $this->refuse($field, "\"$cell\" is not a number."),
                // A code, name, phone or pincode typed as a number in Excel is still text.
                default => is_string($cell) ? $cell : (string) $cell,
            };
        }

        return $row;
    }

    /** The same refusal with the row of the sheet in front, so that it can be found in a long file. */
    public static function refused(int $index, ValidationException $refusal): ValidationException
    {
        $errors = [];
        foreach ($refusal->errors() as $field => $messages) {
            $errors["rows.$index.$field"] = array_map(fn ($message) => 'Excel row '.($index + 2).': '.$message, $messages);
        }

        return ValidationException::withMessages($errors);
    }

    /** Only a column that holds a percentage: "5%" in an amount column must not become 5 rupees. */
    private function withoutPercentSign(string $field, mixed $cell): mixed
    {
        return is_string($cell) && preg_match('/pct|percent|margin/', $field) ? rtrim($cell, " %\t") : $cell;
    }

    private function recordId(string $source, string $field, string $word): int
    {
        return $this->found[$source.'|'.mb_strtolower($word)] ??= $source === 'taxes' ? $this->taxId($field, $word)
            : $this->only($source, $field, $word, 'name') ?? $this->only($source, $field, $word, 'code')
                ?? $this->numbered($source, $word) ?? $this->unknown($field, $word);
    }

    /**
     * "18" or "18%" is the tax with that rate, else the name or code. A number is never read as the record number of a
     * tax here: record 3 can be GST 18, and a product meant for 3 % would be billed at 18 %.
     */
    private function taxId(string $field, string $word): int
    {
        $rate = ImportNumber::from(rtrim($word, ' %'));
        $same = $rate === null ? collect() : StoreQuery::table('taxes')->where('is_active', true)->where('rate', $rate)->orderBy('name')->get(['id', 'name']);
        if ($same->count() > 1) {
            $this->refuse($field, 'More than one tax has '.$rate.' %: '.$same->map(fn ($tax) => "\"$tax->name\"")->implode(', ').'. Type the name of the tax instead.');
        }

        return $same->first()->id ?? $this->only('taxes', $field, $word, 'name') ?? $this->only('taxes', $field, $word, 'code')
            ?? $this->unknown($field, $word);
    }

    /** The one record with this name (or code). Null when there is none. */
    private function only(string $source, string $field, string $word, string $column): ?int
    {
        $query = $this->records($source);
        $text = $column === 'name' && str_starts_with($source, 'configuration:') ? 'COALESCE(value, config_value)' : $column;
        $matches = $query->whereRaw("LOWER($text) = ?", [mb_strtolower($word)])->limit(50)->get();
        // One that is switched off, or a variant with the name of its product, does not stand in the way of the one meant.
        foreach ([fn ($record) => (bool) ($record->is_active ?? true), fn ($record) => ($record->parent_product_id ?? null) === null] as $preferred) {
            $matches = $this->narrow($matches, $preferred);
        }
        if ($matches->count() > 1) {
            $this->refuse($field, "\"$word\" is the $column of more than one record in this shop. "
                .($column === 'name' ? 'Type its code instead, or rename one of them.' : 'Type its name instead.'));
        }

        return $matches->isEmpty() ? null : (int) $matches->first()->id;
    }

    /** @param Collection<int, \stdClass> $matches */
    private function narrow(Collection $matches, \Closure $preferred): Collection
    {
        $kept = $matches->count() > 1 ? $matches->filter($preferred)->values() : $matches;

        return $kept->isEmpty() ? $matches : $kept;
    }

    /** A number is a record number only when no name or code is that number: size "42" and brand "501" are names. */
    private function numbered(string $source, string $word): ?int
    {
        return ctype_digit($word) && $this->records($source)->where('id', $word)->exists() ? (int) $word : null;
    }

    private function records(string $source): Builder
    {
        [$table, $type] = explode(':', $source.':');

        return match ($table) {
            'configuration' => StoreQuery::table('system_configurations')->where(fn ($query) => $query->where('key', $type)
                ->orWhere('config_key', $type)->orWhere('group', $type)->orWhere('group_name', $type)),
            'attribute' => StoreQuery::table('attribute_values')
                ->whereIn('attribute_type_id', StoreQuery::table('attribute_types')->where('code', $type)->select('id')),
            // Entries from before the types were kept apart have no type: the form lists them everywhere.
            'hr' => StoreQuery::table('hr_departments')->where(fn ($query) => $query->where('configuration_type', $type)->orWhereNull('configuration_type')),
            'products' => StoreQuery::table('products')->where('is_service', false),
            default => StoreQuery::table($table),
        };
    }

    private function unknown(string $field, string $word): never
    {
        $this->refuse($field, "\"$word\" is not in this shop. Add it first, or correct it in the file, then upload again.");
    }

    private function refuse(string $field, string $reason): never
    {
        throw ValidationException::withMessages([$field => Str::headline(preg_replace('/_?id$/i', '', $field)).': '.$reason]);
    }
}
