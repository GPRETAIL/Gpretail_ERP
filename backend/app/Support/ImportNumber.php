<?php

namespace App\Support;

/** An amount from an uploaded file, where people type "1,25,000.50" or "₹ 500": a plain (float) would read 1 and 0. */
class ImportNumber
{
    /** Null when the cell is blank or is not a number, so the caller can refuse the row instead of saving a wrong amount. */
    public static function from(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $text = preg_replace('/^(₹|Rs\.?|INR)|[\s,\x{00A0}]/iu', '', trim((string) $value));

        return is_numeric($text) ? (float) $text : null;
    }
}
