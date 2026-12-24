<?php

namespace App\Services\Documents;

/**
 * Finds a bill's fields in the plain text or Markdown an OCR service returns (OCR.space, Space OCR) or a PDF holds.
 * Rows are recognised by their own arithmetic (quantity x rate = amount), so names that hold numbers stay whole:
 * "47 10 PLATE SET 12 140.00 1,680.00" is row 47, "10 PLATE SET".
 */
class InvoiceTextParser
{
    private const NUMBER = '\d[\d,]*(?:\.\d+)?';

    private const DATE = '\d{1,2}[-\/. ]\d{1,2}[-\/. ]\d{2,4}|\d{4}-\d{1,2}-\d{1,2}|\d{1,2}[-\/. ][A-Za-z]{3,9}[-\/. ,]+\d{2,4}';

    /** Column headings, the more exact ones first. */
    private const COLUMNS = [
        'sr_no' => '/^(s\.?\s*n[o0]?|sr|sl|si|#|no)\b/i',
        'hsn' => '/\b(hsn|sac)\b/i',
        'mrp' => '/\bm\.?r\.?p\b/i',
        'rate' => '/\b(rate|price|cost)\b/i',
        'quantity' => '/\b(qty|quantity|pcs|pieces|nos)\b/i',
        'discount_percent' => '/\b(disc|discount|dis)\b.*%|%.*\bdisc/i',
        'discount_amount' => '/\b(disc|discount)\b/i',
        'tax_percent' => '/\b(gst|tax|igst)\b.*%|%.*\b(gst|tax)\b|^gst$/i',
        'taxable_amount' => '/\btaxable\b/i',
        'amount' => '/\b(amount|amt|total|value)\b/i',
        'unit' => '/\b(unit|uom|per)\b/i',
        'description' => '/desc|particular|item|product|goods|details|name/i',
    ];

    /** One page of text, in the same shape a vision AI answers (see InvoicePrompt::schema). */
    public static function parse(string $text): array
    {
        $lines = array_values(array_filter(array_map(fn ($line) => trim(str_replace("\u{00A0}", ' ', $line)), preg_split('/\R/u', $text) ?: []), fn ($line) => $line !== ''));
        $header = self::headerLine($lines);
        [$items, $rest] = self::items($lines, $header);
        $flat = fn (array $rows) => array_map(fn ($line) => trim((string) preg_replace('/[\s|*]+/u', ' ', $line)), $rows);
        $top = $flat(array_slice($lines, 0, $header ?? count($lines)));
        $all = implode("\n", $flat($lines));
        $rest = $flat($rest);
        $sum = array_sum(array_map(fn ($i) => $i['amount'] ?? 0, $items));

        return [
            'supplier' => [
                'name' => self::supplierName($top),
                'gstin' => self::find('/\b\d{2}[A-Z0-9]{5}[0-9OISB]{4}[A-Z0-9]{2}[Z2][A-Z0-9]\b/i', $all),
                'phone' => self::find('/\b(?:phone|ph|mobile|mob|tel|cell|contact)\b[^\d+\n]{0,12}(\+?\d[\d\s-]{8,13}\d)/i', implode("\n", $top) ?: $all),
                'address' => self::address($top),
            ],
            'invoice' => [
                'number' => self::find('/\b(?:invoice|inv|bill|estimate|memo)\s*(?:no|number|num|#)\b[.\s:#-]*([A-Z0-9][A-Z0-9.\/_-]*\d[A-Z0-9.\/_-]*)/i', $all),
                'date' => self::find('/\b(?:invoice|inv|bill)?\s*(?:date|dated|dt)\b[.\s:-]*('.self::DATE.')/i', $all) ?? self::find('/(?<!\d)('.self::DATE.')(?!\d)/', implode("\n", $top)),
                'due_date' => self::find('/\bdue\s*(?:date|on)?\b[.\s:-]*('.self::DATE.')/i', $all),
            ],
            'transport' => [
                'name' => self::find('/\b(?:transport(?:er)?(?:\s*name)?|carrier|courier|dispatch(?:ed)?\s*through)\b\s*[:\-]\s*([A-Z][A-Z\s&.]{2,40}?)(?=\s{2}|\n|$)/i', $all),
                'lr_no' => self::find('/\b(?:l\.?r|bilty|docket|g\.?r|c\.?n)\.?\s*(?:no|number|#)\b[.\s:-]*([A-Z0-9\/-]*\d[A-Z0-9\/-]*)/i', $all),
                'lr_date' => self::find('/\b(?:l\.?r|g\.?r|bilty|docket)\.?\s*date\b[.\s:-]*('.self::DATE.')/i', $all),
                'vehicle_no' => self::find('/\b([A-Z]{2}[-\s]?\d{1,2}[-\s]?[A-Z]{1,3}[-\s]?\d{4})\b/', $all),
                'eway_bill_no' => self::find('/\be[-\s]?way\s*bill\b[^\d\n]{0,12}(\d{4}\s?\d{4}\s?\d{4})\b/i', $all),
                'packages_count' => self::find('/\b(?:packages|pkgs|bundles|cartons|parcels|bags)\b[.\s:-]*(\d{1,4})\b/i', $all),
                'weight_kg' => self::find('/\b(?:gross\s*wt|net\s*wt|weight|wt)\b[.\s:-]*('.self::NUMBER.')/i', $all),
                'freight_charges' => self::amount($rest, '/\b(?:freight|cartage)\b/i'),
            ],
            'items' => $items,
            'tax' => [
                'cgst' => self::amount($rest, '/\bcgst|central tax/i'),
                'sgst' => self::amount($rest, '/\bsgst|\butgst|state tax/i'),
                'igst' => self::amount($rest, '/\bigst|integrated tax/i'),
                'round_off' => self::amount($rest, '/\bround(?:ing|ed)?\s*-?\s*off|\brounding/i'),
            ],
            'totals' => [
                'subtotal' => self::amount($rest, '/\bsub\s*-?\s*total|taxable value|assessable value/i'),
                'total_discount' => self::amount($rest, '/\bdiscount|\bless\b/i'),
                'grand_total' => self::amount($rest, '/\bgrand\s*total|\btotal\s*net\b|\bnet\s*(?:total|amount|payable)|invoice total|amount payable|bill amount|total invoice value/i')
                    ?? self::amount($rest, '/^total\b/i'),
            ],
            // The rows' own sum, when the page prints it anywhere below them.
            'page_total' => $sum > 0 && self::printed($rest, $sum) ? $sum : null,
        ];
    }

    private static function headerLine(array $lines): ?int
    {
        foreach ($lines as $i => $line) {
            if (count(array_intersect(['quantity', 'rate', 'amount', 'description'], self::columns($line))) >= 3) {
                return $i;
            }
        }

        return null;
    }

    /** The column each heading stands for. A line without separators has its words matched in order. */
    private static function columns(string $line): array
    {
        $cells = self::cells($line);
        if (count($cells) < 3) {
            $cells = preg_split('/\s+/', (string) preg_replace('/\b(unit)\s+(price|rate|cost)\b/i', '$2', $line)) ?: [];
        }

        return array_map(function (string $cell) {
            foreach (self::COLUMNS as $column => $pattern) {
                if (preg_match($pattern, $cell)) {
                    return $column;
                }
            }

            return '';
        }, $cells);
    }

    private static function cells(string $line): array
    {
        if (str_contains($line, '|')) {
            return array_map(fn ($cell) => trim($cell, " \t*"), explode('|', trim($line, "| \t")));
        }

        return array_map('trim', preg_split(str_contains($line, "\t") ? '/\t+/' : '/\s{2,}/', $line) ?: []);
    }

    /** @return array{list<array>, list<string>} The rows, and every other line below the table's heading. */
    private static function items(array $lines, ?int $header): array
    {
        if ($header === null) {
            return [[], $lines];
        }
        $columns = self::columns($lines[$header]);
        $items = $rest = [];
        $serial = null;
        foreach (array_slice($lines, $header + 1) as $line) {
            if (preg_match('/^[\s|:\-]+$/', $line)) {
                continue; // The rule under a Markdown heading, or an empty row.
            }
            $again = self::columns($line);
            if (count(array_intersect(['quantity', 'rate', 'amount', 'description'], $again)) >= 3) {
                $columns = $again;

                continue;
            }
            $row = self::rowByColumns(self::cells($line), $columns) ?? self::rowByArithmetic($line, $serial, $columns);
            if ($row === null) {
                $rest[] = $line;

                continue;
            }
            $serial = $row['sr_no'] ?? $serial;
            $items[] = $row;
        }

        return [$items, $rest];
    }

    /** A row whose cells line up with the headings. */
    private static function rowByColumns(array $cells, array $columns): ?array
    {
        if (count($cells) < 3 || count($cells) !== count($columns)) {
            return null;
        }
        $row = [];
        foreach ($columns as $i => $column) {
            if ($column !== '' && ! isset($row[$column])) {
                $row[$column] = $cells[$i];
            }
        }
        $quantity = InvoiceFigures::number($row['quantity'] ?? null);
        $rate = InvoiceFigures::number($row['rate'] ?? null);
        $amount = InvoiceFigures::number($row['amount'] ?? $row['taxable_amount'] ?? null);
        $name = trim((string) ($row['description'] ?? ''), ' -');
        if ($name === '' || ! preg_match('/[\p{L}\d]/u', $name) || self::isTotal($name) || count(array_filter([$quantity, $rate, $amount], fn ($n) => $n !== null)) < 2) {
            return null;
        }
        if (! isset($row['unit']) && preg_match('/[a-z]{2,}/i', (string) ($row['quantity'] ?? ''), $m)) {
            $row['unit'] = ucfirst(strtolower($m[0]));
        }

        return ['sr_no' => preg_match('/^\d+/', (string) ($row['sr_no'] ?? ''), $m) ? (int) $m[0] : null, 'description' => $name,
            'quantity' => $quantity, 'rate' => $rate, 'amount' => $amount] + $row;
    }

    /** A row in one run of text: its last figures are the ones where quantity x rate gives the amount. */
    private static function rowByArithmetic(string $line, ?int $lastSerial, array $columns): ?array
    {
        $words = preg_split('/[\s|]+/u', trim($line, "| \t")) ?: [];
        if (count($words) < 3 || self::isTotal(implode(' ', $words))) {
            return null;
        }
        $serial = null;
        if (in_array('sr_no', $columns, true) && preg_match('/^(\d{1,4})[.)]?$/', $words[0], $m) && ($lastSerial === null || (int) $m[1] === $lastSerial + 1) && preg_match('/\p{L}/u', implode('', array_slice($words, 1)))) {
            $serial = (int) $m[1];
            array_shift($words);
        }
        // The figures at the end of the row, from the right, with the units and signs between them.
        $figures = [];
        for ($i = count($words) - 1; $i > 0; $i--) {
            if (preg_match('/^(?:₹|rs\.?)?'.self::NUMBER.'(?:\/-)?$/iu', $words[$i])) {
                $figures[] = [$i, (float) InvoiceFigures::number($words[$i])];
            } elseif (! preg_match('/^(?:%|-|@|x|₹|rs\.?|pcs?|nos?|mtrs?|meters?|box|boxes|sets?|kgs?|rolls?|pairs?|dozen|doz|\d+(?:\.\d+)?%)$/iu', $words[$i])) {
                break;
            }
        }
        if (count($figures) < 2) {
            return null;
        }
        $amount = $figures[0][1];
        $found = null;
        for ($r = 1; $r < count($figures) && ! $found; $r++) {
            for ($q = $r + 1; $q < count($figures) && ! $found; $q++) {
                if (abs($figures[$q][1] * $figures[$r][1] - $amount) <= max(1, $figures[$q][1] * 0.005)) {
                    $found = [$q, $r];
                }
            }
        }
        $found ??= count($figures) >= 3 ? [2, 1] : null; // Not equal: a discount, or a misread figure that is reported later.
        [$quantity, $rate, $at] = $found ? [$figures[$found[0]][1], $figures[$found[1]][1], $figures[$found[0]][0]] : [null, $figures[1][1], $figures[1][0]];
        $name = array_slice($words, 0, $at);
        $hsn = in_array('hsn', $columns, true) && count($name) > 1 && preg_match('/^\d{4,8}$/', end($name)) ? array_pop($name) : null;
        $name = trim(implode(' ', $name), ' -|:');
        if (! preg_match('/\p{L}/u', $name)) {
            return null;
        }

        return ['sr_no' => $serial, 'description' => $name, 'hsn' => $hsn, 'quantity' => $quantity, 'rate' => $rate, 'amount' => $amount,
            'unit' => preg_match('/\b(pcs|mtr|nos|box|set|kg|roll|pair|dozen)s?\b/i', implode(' ', array_slice($words, $at)), $m) ? ucfirst(strtolower($m[1])) : null];
    }

    private static function isTotal(string $text): bool
    {
        return preg_match('/^(sub\s*-?\s*total|grand|total|net\s|cgst|sgst|igst|round|thank|amount\s|less\b|add\b|discount|freight|taxable|brought|carried|continued|bank|b\/f|c\/f)/i', trim($text)) === 1;
    }

    private static function supplierName(array $lines): ?string
    {
        foreach (array_slice($lines, 0, 8) as $line) {
            $line = trim($line, ' #*|');
            if (preg_match_all('/\p{L}/u', $line) >= 4 && ! preg_match('/invoice|estimate|quotation|cash\s*memo|gstin|gst\s*no|bill\s*(no|to)|\bdate\b|original|duplicate|triplicate|^sri\s.*(thunai|namah)|\bpage\b|:/iu', $line)) {
                return $line;
            }
        }

        return null;
    }

    private static function address(array $lines): ?string
    {
        $found = [];
        foreach (array_slice($lines, 1, 8) as $line) {
            if (preg_match('/invoice|gstin|bill to|buyer|ship to|\bdate\b/i', $line)) {
                if ($found !== []) {
                    break;
                }
            } elseif (preg_match('/road|street|nagar|colony|bazaar|market|lane|floor|complex|cross|dist|\b\d{6}\b/i', $line)) {
                $found[] = $line;
            }
        }

        return $found === [] ? null : implode(', ', $found);
    }

    private static function find(string $pattern, string $text): ?string
    {
        return preg_match($pattern, $text, $m) ? (trim((string) ($m[1] ?? $m[0])) ?: null) : null;
    }

    /** The last figure on the first line with this label. A figure followed by % is a rate, not an amount. */
    private static function amount(array $lines, string $label): ?float
    {
        foreach ($lines as $line) {
            if (preg_match($label, $line) && preg_match_all('/(?:\(\s*-?\s*\)\s*|-\s*)?'.self::NUMBER.'(?![\d,.]*\s*%)/', $line, $m)) {
                $figure = InvoiceFigures::number(end($m[0]));
                if ($figure !== null) {
                    return $figure;
                }
            }
        }

        return null;
    }

    private static function printed(array $lines, float $amount): bool
    {
        preg_match_all('/'.self::NUMBER.'/', implode("\n", $lines), $m);

        return array_filter($m[0], fn ($n) => abs((float) InvoiceFigures::number($n) - $amount) <= 1) !== [];
    }
}
