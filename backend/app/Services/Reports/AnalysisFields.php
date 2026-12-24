<?php

namespace App\Services\Reports;

use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use App\Support\WholeList;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * What the Analytical pages (Stock Analyzer, Sales Comparer, Sales vs Purchase, Sales vs Stock) can group by.
 * The pages list the same fields (frontend features/analytical/utils/analysisFields.js); a test keeps the two in step.
 */
class AnalysisFields
{
    /** Rows of one report; a longer one says it was cut (WholeList::notice). */
    public const CAP = 10000;

    private const COST = 'COALESCE(NULLIF(v.cost_price, 0), p.cost_price, 0)';

    private const PRICE = 'COALESCE(NULLIF(v.selling_price, 0), p.selling_price, 0)';

    /** Upper ends of the ranges; a value belongs to the first one it is below. */
    private const PRICE_ENDS = [250, 500, 1000, 2000, 5000];

    private const MARGIN_ENDS = [0, 10, 20, 30, 40, 50];

    private const AGE_ENDS = [31, 61, 91, 181, 366];

    /** Kept on the item itself (p) or its size/colour (v): known for every line. [value, label column, its table, join on]. */
    private const ITEM = [
        'brand' => ['p.brand_id', 'brands.name', 'brands', 'p.brand_id'],
        'product_group' => ['p.category_id', 'categories.name', 'categories', 'p.category_id'],
        'hsn_code' => ['p.hsn_code'],
        'type' => ['p.type'],
        'section' => ['p.section'],
        'product' => ['p.name'],
        'item' => ['p.name'],
        'product_code' => ['p.code'],
        'barcode' => ['p.barcode'],
        'size' => ['v.size_id', 'sizes.name', 'sizes', 'v.size_id'],
        'colour' => ['v.color_id', 'attribute_values.name', 'attribute_values', 'v.color_id'],
        'design' => ["NULLIF(v.design_no, '')"],
        'tax_percentage' => ['taxes.rate', null, 'taxes', 'COALESCE(p.sales_tax_id, p.tax_id)'],
        'sales_tax' => ['taxes.id', 'taxes.name', 'taxes', 'COALESCE(p.sales_tax_id, p.tax_id)'],
        'purchase_tax' => ['taxes.id', 'taxes.name', 'taxes', 'COALESCE(p.purchase_tax_id, p.tax_id)'],
        'sale_rate' => [self::PRICE],
        'purchase_rate' => [self::COST],
        'sale_rate_range' => ['range:price', self::PRICE],
        'purchase_rate_range' => ['range:price', self::COST],
        'sale_margin_range' => ['range:margin'],
    ];

    /** Known from the purchase the pieces on the shelf came in with (Stock Analyzer only). */
    private const ORIGIN = [
        'invoice_no' => "COALESCE(NULLIF(dp.invoice_no, ''), NULLIF(pi.supplier_invoice_no, ''), pi.invoice_no)",
        'invoice_date' => 'COALESCE(dp.invoice_date, pi.supplier_invoice_date, pi.invoice_date)',
        'purchase_date' => 'COALESCE(dp.purchase_date, pi.invoice_date)',
        'purchase_month' => 'SUBSTR(COALESCE(dp.purchase_date, pi.invoice_date), 1, 7)',
        'purchase_year' => 'SUBSTR(COALESCE(dp.purchase_date, pi.invoice_date), 1, 4)',
        'supplier' => 'sup.id',
        'supplier_city' => "NULLIF(sup.city, '')",
        'stock_age_range' => 'range:age',
        'material' => 'ie.material_id',
        'pattern' => 'ie.pattern_id',
        'style' => 'ie.style_id',
        'sleeve' => 'ie.sleeve_id',
        'fit' => 'ie.fit_id',
    ];

    /** Fields shown in their own order (oldest or lowest first) instead of the largest amount first. */
    private const IN_ORDER = ['invoice_date', 'purchase_date', 'purchase_month', 'purchase_year', 'sale_date', 'sale_month', 'sale_year', 'stock_age_range',
        'sale_rate_range', 'purchase_rate_range', 'sale_margin_range', 'sale_rate', 'purchase_rate', 'tax_percentage'];

    /** @return list<string> */
    public static function of(string $page): array
    {
        $item = [...array_keys(self::ITEM), 'company'];

        return match ($page) {
            'stock' => [...$item, ...array_keys(self::ORIGIN)],
            'sales' => [...$item, 'customer', 'sale_date', 'sale_month', 'sale_year'],
            default => $item,
        };
    }

    public static function notice(string $field): string
    {
        return '"'.ucwords(str_replace('_', ' ', $field)).'" is not kept in Vynerix, so this report cannot group by it. Choose another field.';
    }

    /**
     * Groups lines ($line alias, with a product and maybe a variant) under a header ($header alias, with the store) by a field:
     * adds the joins and returns group_value, group_label and the sums.
     *
     * @param  array<string, string>  $sums  alias => SQL
     */
    public static function group(Builder $query, string $field, string $line, string $header, array $sums, ?string $dateColumn = null): Collection
    {
        [$value, $label, $table, $on] = [...match (true) {
            $field === 'company' => ["$header.store_id", 'stores.name', 'stores', "$header.store_id"],
            $field === 'customer' => ["$header.customer_id", 'customers.name', 'customers', "$header.customer_id"],
            $field === 'sale_date' => [BusinessDay::dateSql($dateColumn)],
            $field === 'sale_month' => ['SUBSTR('.BusinessDay::dateSql($dateColumn).', 1, 7)'],
            $field === 'sale_year' => ['SUBSTR('.BusinessDay::dateSql($dateColumn).', 1, 4)'],
            default => self::ITEM[$field],
        }, null, null, null];
        if (str_starts_with($value, 'range:')) {
            $value = $value === 'range:margin' ? self::marginRange() : self::range((string) $label, self::PRICE_ENDS);
            $label = null;
        }
        $query->leftJoin('products as p', 'p.id', '=', "$line.product_id")->leftJoin('product_variants as v', 'v.id', '=', "$line.variant_id");
        if ($table) {
            $query->leftJoin($table, fn ($join) => $join->whereRaw("$table.id = $on"));
        }

        return self::run($query, $value, $label, $sums);
    }

    /**
     * Stock by the purchase it came in with. Each batch still on the shelf knows its purchase; stock outside any batch
     * (opening stock, items without sizes, goods sold before they were received) makes up the rest, shown as not recorded.
     *
     * @param  array<string, string>  $sums  alias => SQL per piece, multiplied by the pieces
     */
    public static function stockByOrigin(string $field, ?int $storeId, array $sums): Collection
    {
        $total = fn (string $pieces) => array_map(fn ($each) => "COALESCE(SUM($pieces * $each), 0)", $sums);
        $batches = StoreQuery::table('stock_batches as b')->where('b.remaining_qty', '>', 0)->when($storeId, fn ($q) => $q->where('b.store_id', $storeId))
            ->join('product_variants as v', 'v.id', '=', 'b.variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id');
        $all = StoreQuery::table('stocks as s')->when($storeId, fn ($q) => $q->where('s.store_id', $storeId))->join('products as p', 'p.id', '=', 's.product_id')
            ->selectRaw(self::columns($total('s.quantity')))->first();
        $inBatches = (clone $batches)->selectRaw(self::columns($total('b.remaining_qty')))->first();

        // An Inventory Entry made against a purchase invoice leads to that invoice.
        $batches->leftJoin('direct_purchases as dp', fn ($join) => $join->on('dp.id', '=', 'b.reference_id')->where('b.reference_type', 'DIRECT_PURCHASE'))
            ->leftJoin('inventory_entries as ie', fn ($join) => $join->on('ie.id', '=', 'b.reference_id')->where('b.reference_type', 'INVENTORY_ENTRY'))
            ->leftJoin('purchase_invoices as pi', fn ($join) => $join->whereRaw("pi.id = CASE b.reference_type WHEN 'PURCHASE_INVOICE' THEN b.reference_id WHEN 'INVENTORY_ENTRY' THEN ie.invoice_id END"))
            ->leftJoin('suppliers as sup', fn ($join) => $join->whereRaw('sup.id = COALESCE(dp.supplier_id, pi.supplier_id, ie.supplier_id)'));
        $value = self::ORIGIN[$field];
        $label = ['supplier' => 'sup.name', 'invoice_no' => 'sup.name'][$field] ?? null;
        if ($field === 'stock_age_range') {
            $value = 'CASE';
            foreach (self::AGE_ENDS as $index => $days) {
                $value .= " WHEN b.received_at >= '".BusinessDay::start(CarbonImmutable::now(BusinessDay::tz())->subDays($days - 1))->toDateTimeString()."' THEN $index";
            }
            $value .= ' ELSE '.count(self::AGE_ENDS).' END';
        } elseif (str_starts_with($value, 'ie.')) {
            $batches->leftJoin('attribute_values', 'attribute_values.id', '=', $value);
            $label = 'attribute_values.name';
        }
        // Two suppliers can use the same invoice number, so each is its own row.
        $rows = self::run($batches, $value, $label, $total('b.remaining_qty'), $field === 'invoice_no' ? 'sup.id' : null);

        $rest = array_map(fn ($alias) => round((float) $all->$alias - (float) $inBatches->$alias, 3), array_combine(array_keys($sums), array_keys($sums)));
        if (array_filter($rest)) {
            $blank = $rows->first(fn ($row) => $row->group_value === null);
            if (! $blank) {
                $rows->push($blank = (object) ['group_value' => null, 'group_label' => null, ...array_fill_keys(array_keys($sums), 0)]);
            }
            foreach ($rest as $alias => $amount) {
                $blank->$alias = (float) $blank->$alias + $amount;
            }
        }

        return $rows;
    }

    /** How a group reads on the page. */
    public static function describe(string $field, object $row): string
    {
        $value = $row->group_value;
        $label = $row->group_label ?? null;
        if ($value === null || $value === '') {
            return match (true) {
                in_array($field, ['invoice_no', 'invoice_date'], true) => 'No invoice recorded',
                in_array($field, ['purchase_date', 'purchase_month', 'purchase_year'], true) => 'No purchase recorded',
                in_array($field, ['supplier', 'supplier_city'], true) => 'Not recorded',
                $field === 'stock_age_range' => 'Date received not known',
                default => '(Blank)',
            };
        }

        return match (true) {
            $field === 'invoice_no' => $label ? "$value ($label)" : (string) $value,
            in_array($field, ['invoice_date', 'purchase_date', 'sale_date'], true) => CarbonImmutable::parse($value)->format('d-m-Y'),
            in_array($field, ['purchase_month', 'sale_month'], true) => CarbonImmutable::parse("$value-01")->format('M Y'),
            in_array($field, ['sale_rate_range', 'purchase_rate_range'], true) => self::rangeName(self::PRICE_ENDS, (int) $value, '₹', ''),
            $field === 'sale_margin_range' => (int) $value < 0 ? 'No sale rate' : self::rangeName(self::MARGIN_ENDS, (int) $value, '', '%', 'Selling below cost'),
            $field === 'stock_age_range' => self::rangeName(self::AGE_ENDS, (int) $value, '', ' days'),
            in_array($field, ['sale_rate', 'purchase_rate'], true) => number_format((float) $value, 2, '.', ''),
            $field === 'tax_percentage' => (float) $value.'%',
            default => (string) ($label ?: $value),
        };
    }

    /** The rows in the order they are shown: dates and ranges from the first on, anything else by its largest amount. */
    public static function sort(Collection $rows, string $field, string $amount): Collection
    {
        return (in_array($field, self::IN_ORDER, true)
            ? $rows->sort(fn ($a, $b) => [$a['sort'] === null, $a['sort']] <=> [$b['sort'] === null, $b['sort']])
            : $rows->sortByDesc($amount))->map(fn ($row) => array_diff_key($row, ['sort' => 0]))->values();
    }

    /** Grouped by the name of the result: MySQL refuses a calculated value repeated in GROUP BY. */
    private static function run(Builder $query, string $value, ?string $label, array $sums, ?string $alsoBy = null): Collection
    {
        $query->selectRaw("$value as group_value, ".($label ? "MAX($label)" : 'NULL').' as group_label, '.self::columns($sums))->groupBy('group_value')->when($alsoBy, fn ($q) => $q->groupBy($alsoBy))
            ->orderByDesc(array_key_first($sums));

        return WholeList::capped($query, self::CAP);
    }

    private static function columns(array $sums): string
    {
        return implode(', ', array_map(fn ($sql, $alias) => "$sql as $alias", $sums, array_keys($sums)));
    }

    /** 0 for a value below the first end, 1 below the second, and so on. */
    private static function range(string $sql, array $ends): string
    {
        return 'CASE '.implode(' ', array_map(fn ($end, $index) => "WHEN $sql < $end THEN $index", $ends, array_keys($ends))).' ELSE '.count($ends).' END';
    }

    private static function marginRange(): string
    {
        $margin = '('.self::PRICE.' - '.self::COST.') * 100.0 / '.self::PRICE;

        return 'CASE WHEN '.self::PRICE.' <= 0 THEN -1 '.substr(self::range($margin, self::MARGIN_ENDS), 5);
    }

    private static function rangeName(array $ends, int $index, string $before, string $after, ?string $first = null): string
    {
        if ($index === 0) {
            return $first ?? ($before ? "Below $before{$ends[0]}" : '0 to '.($ends[0] - 1).$after);
        }
        $from = $ends[$index - 1];

        return isset($ends[$index]) ? "$before$from to $before".($after === '%' ? 'below '.$ends[$index] : $ends[$index] - ($before ? 0.01 : 1)).$after : "$before$from$after or more";
    }
}
