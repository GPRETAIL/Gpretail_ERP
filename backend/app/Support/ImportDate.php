<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** A day from an uploaded file: 2026-03-31, 31-03-2026, 31/03/2026, 31.03.2026 or Excel's own day number. */
class ImportDate
{
    /** Null when the cell is blank or is not one of these, so the caller can refuse the row instead of saving a wrong day. */
    public static function from(mixed $value): ?string
    {
        $text = trim((string) $value);
        if (is_numeric($text)) {
            // Excel's numbers for 1910 to 2099. "1990" or "31032026" is a year or a day typed without dashes, not a day number.
            return (float) $text >= 3654 && (float) $text < 73051 ? Carbon::create(1899, 12, 30)->addDays((int) $text)->toDateString() : null;
        }
        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'd.m.Y'] as $format) {
            // Written back the same way, so that 31-02-2026 is refused and does not become 3 March.
            if (Carbon::hasFormat($text, $format) && ($date = Carbon::createFromFormat('!'.$format, $text)) && $date->format($format) === $text) {
                return $date->toDateString();
            }
        }

        return null;
    }
}
