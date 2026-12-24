<?php

namespace App\Services\Documents;

/** What a vision AI is asked for one page of a purchase bill, and the exact shape of its answer. */
class InvoicePrompt
{
    /** @param array{name?: ?string, gstin?: ?string} $shop The shop that received the bill. */
    public static function read(int $page, int $pages, array $shop = []): string
    {
        $part = $pages > 1
            ? "This is photo {$page} of {$pages} of ONE supplier bill. The other photos are read separately: report only what is on this one."
            : 'This is one supplier bill (a PDF may have several pages: read them all).';
        $buyer = trim((string) ($shop['name'] ?? '')) === '' ? ''
            : "\nThe bill was given to the shop \"".self::plain($shop['name']).'"'.(empty($shop['gstin']) ? '' : ' (GSTIN '.self::plain($shop['gstin']).')')
                .'. That shop is the buyer. Never return it as the supplier.';

        return <<<PROMPT
You copy the figures of an Indian shop's purchase bill exactly as printed or written. {$part}{$buyer}

The bill can be a GST tax invoice, or an informal ESTIMATE, quotation, cash memo or handwritten slip with no supplier name, number, date or GST.

READING THE PHOTO
- The photo can be sideways, upside down, tilted, folded, shadowed or blurred. Read along the text's own direction.
- turn_clockwise: the degrees (0, 90, 180 or 270) the photo must be turned clockwise so that the text is upright.
- Faint mirrored text is the other side of the paper showing through. Ignore it.

ITEM ROWS
- Follow each row's ruled line from the item name to its quantity, rate and amount. Do not take a figure from the row above or below.
- Return every row that has an item name, in the printed order. Never skip, merge, shorten or repeat a row, even when there are 100.
- Leave out rows that are blank or have only a serial number or dashes.
- sr_no is the number in the serial number column only. Item names often start with a number of their own: "47 | 10 PLATE SET" is sr_no 47 and description "10 PLATE SET"; "41 | 13 DONGA" is sr_no 41 and description "13 DONGA".
- description: the full name as printed, with its size, colour and design. Do not correct the spelling.
- quantity, rate and amount: the figures printed in that row. amount is the row's last money column.
- After reading a row, check that quantity x rate gives the amount (after any discount). If not, look at that row again. If the bill itself is wrong, return what is printed.
- tax_percent: the row's total GST % (CGST % + SGST %, or IGST %), only if it is printed. mrp and selling_price: only if printed.

TOTALS
- page_total: the printed total of the rows on this photo only.
- brought_forward: an amount carried over from the previous page, printed near the total.
- grand_total: the final amount of the whole bill. Do not subtract handwritten payments, advances or an old balance.
- Figures use Indian commas: 1,04,732.00 is 104732.00.

NEVER GUESS
- Return null for anything that is not on the photo: supplier name, bill number, date, GSTIN, GST, transport. An empty answer is right; an invented one is wrong.
- Words like ESTIMATE, QUOTATION, CASH MEMO, TAX INVOICE, or a blessing at the top are not the supplier's name.
- Dates: DD-MM-YYYY. Indian bills write the day first.
PROMPT;
    }

    /** @param list<string> $problems */
    public static function readAgain(string $first, array $problems): string
    {
        $list = $problems === [] ? '- The photo was sideways. It is upright now.' : '- '.implode("\n- ", $problems);

        return $first."\n\nTHIS PAGE WAS READ ONCE ALREADY, AND THESE POINTS LOOK WRONG:\n{$list}\n"
            .'Read the whole page again from the photo, look closely at those points, and return the complete answer with every row.';
    }

    /** JSON Schema. Every field is required and may be null, which both Gemini and OpenAI's strict mode accept. */
    public static function schema(): array
    {
        $text = ['type' => ['string', 'null']];
        $number = ['type' => ['number', 'null']];
        $whole = ['type' => ['integer', 'null']];

        return self::object([
            'document_type' => $text,
            'turn_clockwise' => ['type' => 'integer'],
            'supplier' => self::object(array_fill_keys(['name', 'gstin', 'phone', 'email', 'address', 'state'], $text)),
            'buyer' => self::object(array_fill_keys(['name', 'gstin'], $text)),
            'invoice' => self::object(array_fill_keys(['number', 'date', 'due_date'], $text)),
            'transport' => self::object(array_fill_keys(['name', 'lr_no', 'lr_date', 'vehicle_no', 'eway_bill_no'], $text)
                + ['packages_count' => $whole, 'weight_kg' => $number, 'freight_charges' => $number]),
            'items' => ['type' => 'array', 'items' => self::object([
                'sr_no' => $whole, 'description' => ['type' => 'string'], 'hsn' => $text, 'quantity' => $number, 'unit' => $text, 'rate' => $number,
                'discount_percent' => $number, 'discount_amount' => $number, 'tax_percent' => $number, 'amount' => $number,
                'selling_price' => $number, 'mrp' => $number,
            ])],
            'page_total' => $number,
            'brought_forward' => $number,
            'tax' => self::object(array_fill_keys(['cgst', 'sgst', 'igst', 'cess', 'round_off'], $number)),
            'totals' => self::object(array_fill_keys(['subtotal', 'total_discount', 'other_charges', 'grand_total'], $number)),
        ]);
    }

    private static function object(array $fields): array
    {
        return ['type' => 'object', 'properties' => $fields, 'required' => array_keys($fields), 'additionalProperties' => false];
    }

    private static function plain(string $value): string
    {
        return mb_substr(trim((string) preg_replace('/[\s"]+/u', ' ', $value)), 0, 120);
    }
}
