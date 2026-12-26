<?php

namespace App\Services\Documents;

/**
 * Turns what a reading service returned into the shape the screens use, and checks the figures against each other:
 * every row's quantity x rate, the serial numbers, each page's total and the bill's total. What does not add up is
 * reported as a warning. Nothing is made up: a value that is not on the bill stays null.
 */
class InvoiceFigures
{
    private const GST_RATES = [0.1, 0.25, 1, 1.5, 3, 5, 6, 7.5, 12, 18, 28, 40];

    // ── Reading single values ─────────────────────────────────────────────────

    /** A figure as printed on Indian bills: "1,04,732.00", "₹ 1,200/-", "(-) 0.26", "2,160.00". Null for "-" or text. */
    public static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        if (! is_string($value) || ! preg_match('/(\(?\s*-\s*\)?|\()?\s*(?:₹|rs\.?|inr)?\s*(-)?\s*(\d[\d,]*(?:\.\d+)?|\.\d+)/iu', $value, $m)) {
            return null;
        }
        $number = (float) str_replace(',', '', $m[3]);

        return $m[1] !== '' || $m[2] !== '' ? -$number : $number;
    }

    /** Any date printed day first ("16-9-2025", "16.09.25", "16-Sep-2025") as YYYY-MM-DD, or null. */
    public static function date(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';
        if (preg_match('/\b(\d{4})[-\/. ](\d{1,2})[-\/. ](\d{1,2})\b/', $text, $m)) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/\b(\d{1,2})[-\/. ](\d{1,2})[-\/. ](\d{4}|\d{2})\b/', $text, $m)) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?[-\/. ,]*([a-z]{3})[a-z]*[-\/. ,]*(\d{4}|\d{2})\b/i', $text, $m)) {
            $month = (int) array_search(strtolower($m[2]), ['', 'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true);
            [$day, $year] = [(int) $m[1], (int) $m[3]];
        } else {
            return null;
        }
        $year += $year < 100 ? 2000 : 0;

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /** A GSTIN with look-alike letters and digits put right (O for 0, I for 1...) where its fixed pattern tells which. */
    public static function gstin(mixed $value): ?string
    {
        $text = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', is_string($value) ? $value : ''));
        if (strlen($text) !== 15) {
            return $text === '' ? null : $text;
        }
        foreach (str_split('DDLLLLLDDDDL.Z.') as $i => $kind) {
            $text[$i] = match ($kind) {
                'D' => strtr($text[$i], 'OQDILZSBG', '000112586'),
                'L' => strtr($text[$i], '01258', 'OIZSB'),
                'Z' => strtr($text[$i], '2', 'Z'),
                default => $text[$i],
            };
        }
        // The last character is a check digit: try the look-alikes only where they make it correct.
        foreach ([[12, 14], [14], [12]] as $places) {
            if (self::gstinIsValid($text)) {
                break;
            }
            foreach (['01258' => 'OIZSB', 'OIZSB' => '01258'] as $from => $to) {
                $other = $text;
                foreach ($places as $i) {
                    $other[$i] = strtr($other[$i], (string) $from, $to);
                }
                if (self::gstinIsValid($other)) {
                    $text = $other;
                }
            }
        }

        return $text;
    }

    public static function gstinIsValid(string $gstin): bool
    {
        if (! preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][A-Z\d]Z[A-Z\d]$/', $gstin)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 14; $i++) {
            $product = (int) base_convert($gstin[$i], 36, 10) * ($i % 2 + 1);
            $sum += intdiv($product, 36) + $product % 36;
        }

        return strtoupper(base_convert((string) ((36 - $sum % 36) % 36), 10, 36)) === $gstin[14];
    }

    // ── One page ──────────────────────────────────────────────────────────────

    /** One page's answer with its figures as numbers and its blank rows removed. */
    public static function page(array $raw): array
    {
        $raw['items'] = array_values(array_filter(array_map(self::item(...), array_filter((array) ($raw['items'] ?? []), 'is_array'))));
        foreach (['page_total', 'brought_forward'] as $key) {
            $raw[$key] = self::number($raw[$key] ?? null);
        }

        return $raw;
    }

    private static function item(array $row): ?array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['description'] ?? '')), " \t|-");
        [$quantity, $rate, $amount] = [self::number($row['quantity'] ?? null), self::number($row['rate'] ?? null), self::number($row['amount'] ?? $row['taxable_amount'] ?? null)];
        if ($name === '' || ($quantity === null && $rate === null && $amount === null)) {
            return null; // A ruled row nobody filled in.
        }
        $percent = self::number($row['discount_percent'] ?? null);
        $printedDiscount = self::number($row['discount_amount'] ?? $row['discount'] ?? null);
        $discount = fn (float $gross) => $printedDiscount ?? round($gross * ($percent ?? 0) / 100, 2);

        // Two of the three figures give the third.
        if ($amount !== null && $quantity && $rate === null) {
            $rate = round(($amount + $discount($amount)) / $quantity, 2);
        } elseif ($amount !== null && $rate && $quantity === null) {
            $quantity = round(($amount + ($printedDiscount ?? 0)) / $rate, 3);
        }
        $quantity ??= 1.0;
        $rate ??= $amount ?? 0.0;
        $discountAmount = $discount($quantity * $rate);

        $tax = self::number($row['tax_percent'] ?? null)
            ?? ((self::number($row['cgst_percent'] ?? null) ?? 0) + (self::number($row['sgst_percent'] ?? null) ?? 0) + (self::number($row['igst_percent'] ?? null) ?? 0) ?: null);

        return [
            'sr_no' => is_numeric($row['sr_no'] ?? null) ? (int) $row['sr_no'] : null,
            'description' => $name,
            'hsn' => preg_match('/\d{4,8}/', (string) ($row['hsn'] ?? ''), $m) ? $m[0] : null,
            'quantity' => $quantity,
            'unit' => trim((string) ($row['unit'] ?? '')) ?: 'Pcs',
            'rate' => $rate,
            'discount' => $discountAmount,
            'discount_percent' => $percent,
            'tax_percent' => $tax,
            'amount' => $amount ?? round($quantity * $rate - $discountAmount, 2),
            'selling_price' => self::positive($row['selling_price'] ?? null),
            'mrp' => self::positive($row['mrp'] ?? null),
        ];
    }

    /** What looks misread on one page, in words the AI is given when it reads the page again. */
    public static function pageProblems(array $page): array
    {
        $items = $page['items'];
        if ($items === []) {
            return ['No item rows were returned. Look for the table of items, printed or handwritten.'];
        }
        $problems = [];
        foreach ($items as $item) {
            if ($wrong = self::rowProblem($item)) {
                $problems[] = $wrong;
            }
        }
        if ($missing = self::missingSerials($items)) {
            $problems[] = 'No row was returned for serial number '.implode(', ', $missing).'.';
        }
        $total = $page['page_total'];
        $sum = array_sum(array_column($items, 'amount'));
        if ($total !== null && abs($sum - $total) > 1 && abs($sum + ($page['brought_forward'] ?? 0) - $total) > 1) {
            $problems[] = 'The amounts of the returned rows add up to '.self::money($sum).', but the total printed on this photo is '.self::money($total).'.';
        }

        return $problems;
    }

    private static function rowProblem(array $item): ?string
    {
        $gross = $item['quantity'] * $item['rate'];
        $net = $gross - $item['discount'];
        $allowed = max(1, $item['quantity'] * 0.005); // Rates are printed to the paisa.
        foreach ([$net, $gross, $net * (1 + ($item['tax_percent'] ?? 0) / 100)] as $expected) {
            if (abs($expected - $item['amount']) <= $allowed) {
                return null;
            }
        }

        return ($item['sr_no'] ? 'Row '.$item['sr_no'].' ' : '').$item['description'].': '.self::plain($item['quantity']).' x '.self::plain($item['rate'])
            .' is '.self::money($net).', but its amount is '.self::money($item['amount']).'.';
    }

    /** Serial numbers skipped between a bill's first and last row. */
    private static function missingSerials(array $items): array
    {
        $serials = array_values(array_filter(array_column($items, 'sr_no'), fn ($n) => $n !== null));
        if (count($serials) !== count($items) || count(array_unique($serials)) !== count($serials)) {
            return [];
        }
        $missing = array_values(array_diff(range(min($serials), max($serials)), $serials));

        return count($missing) <= max(5, count($items) / 2) ? $missing : []; // Otherwise they are not serial numbers.
    }

    // ── The whole bill ────────────────────────────────────────────────────────

    /**
     * @param  list<array>  $pages  Each photo's answer, as page() returned it.
     * @param  array{name?: ?string, gstin?: ?string}  $shop
     */
    public static function bill(array $pages, array $shop = []): array
    {
        $pages = self::inOrder($pages);
        $warnings = [];
        $field = function (string $group, string $key) use ($pages) {
            foreach ($pages as $page) {
                $value = is_array($page[$group] ?? null) ? ($page[$group][$key] ?? null) : null;
                if ($value !== null && $value !== '') {
                    return $value;
                }
            }

            return null;
        };
        $text = fn (string $group, string $key) => ($value = trim((string) (is_scalar($v = $field($group, $key)) ? $v : ''))) === '' || strtolower($value) === 'null' ? null : $value;
        $figure = fn (string $group, string $key) => self::number($field($group, $key));

        $items = self::withoutRepeats($pages);
        $supplier = ['name' => $text('supplier', 'name'), 'gstin' => self::gstin($text('supplier', 'gstin'))];
        $buyer = ['name' => $text('buyer', 'name'), 'gstin' => self::gstin($text('buyer', 'gstin'))];
        if (self::isShop($supplier, $shop)) {
            [$supplier, $buyer] = self::isShop($buyer, $shop) ? [['name' => null, 'gstin' => null], $buyer] : [$buyer, $supplier];
        }

        $tax = ['cgst' => $figure('tax', 'cgst'), 'sgst' => $figure('tax', 'sgst'), 'igst' => $figure('tax', 'igst'),
            'cess' => $figure('tax', 'cess'), 'round_off' => $figure('tax', 'round_off')];
        $taxTotal = (float) array_sum([$tax['cgst'], $tax['sgst'], $tax['igst'], $tax['cess']]);
        $charges = $figure('totals', 'other_charges') ?? 0.0;
        $billDiscount = abs($figure('totals', 'total_discount') ?? 0.0);
        $totals = fn (array $values) => array_values(array_filter($values, fn ($n) => $n !== null && $n > 0));
        $grandTotals = $totals(array_map(fn ($page) => self::number($page['totals']['grand_total'] ?? null), $pages));
        $printed = array_merge($grandTotals, $totals(array_column($pages, 'page_total')));

        $net = fn (array $rows) => (float) array_sum(array_map(fn ($i) => $i['quantity'] * $i['rate'] - $i['discount'], $rows));
        $lines = $net($items);

        // Rates that already include GST: the rows add up to the bill's total although GST is printed below them.
        if ($taxTotal > 1 && self::nearAny($lines, $grandTotals)) {
            $percent = self::gstRate($taxTotal / max(1, $lines - $taxTotal) * 100);
            foreach ($items as &$item) {
                $item['tax_percent'] ??= $percent;
                $by = 1 + ($item['tax_percent'] ?? 0) / 100;
                // As printed, for the page that can show both.
                $item += ['rate_with_gst' => $item['rate'], 'discount_with_gst' => $item['discount']];
                $item['rate'] = round($item['rate'] / $by, 2);
                $item['discount'] = round($item['discount'] / $by, 2);
                $item['amount'] = round($item['quantity'] * $item['rate'] - $item['discount'], 2);
            }
            unset($item);
            $lines = $net($items);
            $warnings[] = self::warning('gst_included', 'The rates on this bill include GST. They are shown here before GST.');
        }

        // GST printed once for the whole bill applies to every row that has none of its own.
        if ($items !== [] && ! array_filter(array_column($items, 'tax_percent'), fn ($p) => $p !== null)) {
            $percent = $taxTotal > 0 ? self::gstRate($taxTotal / max(1, $lines - $billDiscount) * 100) : 0.0;
            if ($percent === null) {
                $warnings[] = self::warning('gst_rate', 'The GST on this bill does not match one GST rate. Choose the purchase tax of each line.');
            }
            $items = array_map(fn ($i) => ['tax_percent' => $percent ?? 0.0] + $i, $items);
        } else {
            $items = array_map(fn ($i) => ['tax_percent' => $i['tax_percent'] ?? 0.0] + $i, $items);
            if ($taxTotal <= 0) {
                $taxTotal = round((float) array_sum(array_map(fn ($i) => ($i['quantity'] * $i['rate'] - $i['discount']) * $i['tax_percent'] / 100, $items)), 2);
            }
        }

        // The bill's total: the printed one the rows lead to, or else the last one printed.
        $expected = $lines + $taxTotal + $charges + ($tax['round_off'] ?? 0);
        $discounted = $expected - $billDiscount;
        $grand = null;
        foreach ([$discounted, $expected] as $sum) {
            foreach ($printed as $total) {
                if ($grand === null && abs($total - $sum) <= 1) {
                    $grand = $total;
                }
            }
        }
        $agrees = $grand !== null;
        if ($agrees && abs($grand - $discounted) > 1) {
            $billDiscount = 0.0; // The discount printed below the rows is already in their amounts.
            $discounted = $expected;
        }
        $grand ??= self::lastPrintedTotal($pages) ?? round($discounted, 2);

        foreach ($items as $i => &$item) {
            $item['check'] = self::rowProblem($item);
        }
        unset($item);

        return [
            'supplier' => $supplier + ['phone' => $text('supplier', 'phone'), 'email' => $text('supplier', 'email'), 'address' => $text('supplier', 'address'),
                'state' => $text('supplier', 'state'), 'state_code' => preg_match('/^\d{2}/', (string) $supplier['gstin'], $m) ? $m[0] : null],
            'buyer' => $buyer,
            'invoice' => ['number' => $text('invoice', 'number'), 'date' => self::date($text('invoice', 'date')), 'due_date' => self::date($text('invoice', 'due_date'))],
            'transport' => ['name' => $text('transport', 'name'), 'lr_no' => $text('transport', 'lr_no'), 'lr_date' => self::date($text('transport', 'lr_date')),
                'vehicle_no' => $text('transport', 'vehicle_no'), 'eway_bill_no' => $text('transport', 'eway_bill_no'),
                'packages_count' => ($count = $figure('transport', 'packages_count')) === null ? null : (int) $count,
                'weight_kg' => $figure('transport', 'weight_kg'), 'freight_charges' => $figure('transport', 'freight_charges')],
            'items' => $items,
            'tax' => $tax,
            'totals' => ['subtotal' => round($lines, 2), 'total_discount' => $billDiscount ?: null, 'other_charges' => $charges ?: null,
                'total_tax' => round($taxTotal, 2), 'grand_total' => round($grand, 2), 'adds_up' => $items !== [] && ($agrees || $printed === [])],
            'warnings' => array_merge($warnings, self::warnings($pages, $items, $supplier, $text('invoice', 'number'), $text('invoice', 'date'), $agrees, $printed, $discounted, $grand)),
        ];
    }

    /** @return list<array{code: string, message: string}> */
    private static function warnings(array $pages, array $items, array $supplier, ?string $number, ?string $date, bool $agrees, array $printed, float $expected, float $grand): array
    {
        $found = [];
        if ($items === []) {
            return [self::warning('no_items', 'No item rows could be read. Take a sharper photo of the whole page in good light, or enter the lines by hand.')];
        }
        foreach ($pages as $n => $page) {
            if ($page['items'] === []) {
                $found[] = self::warning('empty_page', 'No item rows were found on photo '.($n + 1).'. If it has some, take that photo again.');
            }
        }
        $wrong = array_filter($items, fn ($i) => $i['check'] !== null);
        if ($wrong !== []) {
            $found[] = self::warning('rows', count($wrong) === 1 ? '1 line does not add up. It is marked below: check it against the bill.'
                : count($wrong).' lines do not add up. They are marked below: check them against the bill.');
        }
        if ($missing = self::missingSerials($items)) {
            $found[] = self::warning('missing_rows', (count($missing) === 1 ? 'Line ' : 'Lines ').self::ranges($missing).' of the bill '
                .(count($missing) === 1 ? 'was' : 'were').' not read. Add '.(count($missing) === 1 ? 'it' : 'them').' by hand, or take a sharper photo.');
        }
        $first = min(array_map(fn ($i) => $i['sr_no'] ?? 1, $items));
        $carried = max(array_map(fn ($page) => $page['brought_forward'] ?? 0, $pages));
        $numbered = ! in_array(null, array_column($items, 'sr_no'), true);
        if ($numbered && $first > 1 && $first < 1000) {
            $found[] = self::warning('missing_page', "The first line read is number {$first}. Add the photo of the page before it, then read the bill again.");
        } elseif (! $agrees && $carried > 0 && count($pages) === 1) {
            $found[] = self::warning('missing_page', 'This page carries '.self::money($carried).' over from another page. Add that page\'s photo, then read the bill again.');
        } elseif (! $agrees && $printed !== []) {
            $found[] = self::warning('total', 'The lines add up to '.self::money($expected).', but the bill shows '.self::money($grand).'. Check the lines before you save.');
        }
        if ($supplier['gstin'] !== null && ! self::gstinIsValid($supplier['gstin'])) {
            $found[] = self::warning('gstin', 'The supplier GSTIN '.$supplier['gstin'].' is not a valid number. Check it against the bill.');
        }
        $absent = array_keys(array_filter(['supplier name' => $supplier['name'] === null, 'bill number' => $number === null, 'date' => self::date($date) === null]));
        if ($absent !== []) {
            $found[] = self::warning('not_printed', 'Not found on this bill: '.implode(', ', $absent).'. Enter '.(count($absent) === 1 ? 'it' : 'them').' before you save.'
                .($number === null ? ' A bill number left blank is given for you.' : ''));
        }

        return $found;
    }

    /** Photos chosen in the wrong order are put in the order of their serial numbers. */
    private static function inOrder(array $pages): array
    {
        $range = [];
        foreach ($pages as $page) {
            $serials = array_column($page['items'], 'sr_no');
            if ($serials === [] || in_array(null, $serials, true)) {
                return $pages;
            }
            $range[] = [min($serials), max($serials)];
        }
        $order = array_keys($pages);
        usort($order, fn ($a, $b) => $range[$a][0] <=> $range[$b][0]);
        for ($i = 1; $i < count($order); $i++) {
            if ($range[$order[$i]][0] <= $range[$order[$i - 1]][1]) {
                return $pages; // Each page counts from 1 again, or two photos show the same rows.
            }
        }

        return array_map(fn ($i) => $pages[$i], $order);
    }

    /** Every page's rows, once: two photos may show the same part of the bill. */
    private static function withoutRepeats(array $pages): array
    {
        $items = [];
        $seen = [];
        foreach ($pages as $n => $page) {
            foreach ($page['items'] as $item) {
                $key = $item['sr_no'] === null ? null : implode('|', [$item['sr_no'], mb_strtolower($item['description']), $item['amount']]);
                if ($key !== null && isset($seen[$key]) && $seen[$key] !== $n) {
                    continue;
                }
                $seen[$key ?? ''] = $n;
                $items[] = $item;
            }
        }

        return $items;
    }

    private static function isShop(array $party, array $shop): bool
    {
        $same = fn (?string $a, ?string $b) => $a !== null && $b !== null && ($a = preg_replace('/[^a-z0-9]/', '', strtolower($a))) !== '' && $a === preg_replace('/[^a-z0-9]/', '', strtolower($b));

        return $same($party['gstin'], $shop['gstin'] ?? null) || $same($party['name'], $shop['name'] ?? null);
    }

    private static function lastPrintedTotal(array $pages): ?float
    {
        foreach (array_reverse($pages) as $page) {
            $total = self::number($page['totals']['grand_total'] ?? null) ?? $page['page_total'] ?? null;
            if ($total !== null && $total > 0) {
                return $total;
            }
        }

        return null;
    }

    /** The GST rate a printed tax amount stands for, or null when it is a mix of rates. */
    private static function gstRate(float $percent): ?float
    {
        foreach (self::GST_RATES as $rate) {
            if (abs($percent - $rate) <= max(0.03, $rate * 0.01)) {
                return (float) $rate;
            }
        }

        return null;
    }

    private static function nearAny(float $value, array $totals): bool
    {
        return array_filter($totals, fn ($total) => abs($total - $value) <= 1) !== [];
    }

    private static function positive(mixed $value): ?float
    {
        $number = self::number($value);

        return $number !== null && $number > 0 ? $number : null;
    }

    private static function warning(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }

    /** "12", "12 and 13", "12 to 15, 20". */
    private static function ranges(array $numbers): string
    {
        $parts = [];
        foreach ($numbers as $n) {
            $end = count($parts) - 1;
            if ($end >= 0 && $parts[$end][1] === $n - 1) {
                $parts[$end][1] = $n;
            } else {
                $parts[] = [$n, $n];
            }
        }

        return implode(', ', array_map(fn ($p) => $p[0] === $p[1] ? (string) $p[0] : $p[0].($p[1] === $p[0] + 1 ? ' and ' : ' to ').$p[1], $parts));
    }

    private static function plain(float $number): string
    {
        return rtrim(rtrim(number_format($number, 3, '.', ''), '0'), '.');
    }

    /** ₹1,04,732.00 */
    private static function money(float $amount): string
    {
        [$whole, $paise] = explode('.', number_format(abs($amount), 2, '.', ''));
        $head = substr($whole, 0, -3);

        return ($amount < 0 ? '-' : '').'₹'.($head === '' ? '' : preg_replace('/\B(?=(\d\d)+$)/', ',', $head).',').substr($whole, -3).($paise === '00' ? '' : '.'.$paise);
    }
}
