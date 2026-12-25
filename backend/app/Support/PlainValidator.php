<?php

namespace App\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * Names a field the way the page does. Laravel would show the name used in the code: "The items.0.product_id field is
 * required" becomes "The product on line 1 field is required", "The lr no ..." becomes "The LR number ...".
 */
class PlainValidator extends Validator
{
    /** Short forms that people do not say; everything else is the field's own words without "id". */
    private const WORDS = ['no' => 'number', 'qty' => 'quantity', 'perc' => 'percent', 'amt' => 'amount', 'dob' => 'date of birth',
        'lr' => 'LR', 'gstin' => 'GSTIN', 'gst' => 'GST', 'hsn' => 'HSN', 'sac' => 'SAC', 'mrp' => 'MRP', 'pan' => 'PAN', 'tan' => 'TAN',
        'otp' => 'OTP', 'pin' => 'PIN', 'upi' => 'UPI', 'url' => 'link', 'ifsc' => 'IFSC', 'uan' => 'UAN', 'esi' => 'ESI', 'pf' => 'PF'];

    public function getDisplayableAttribute($attribute)
    {
        $name = parent::getDisplayableAttribute($attribute);
        // A name given by the form itself (attributes(), or a language line) is kept.
        if ($name !== $attribute && $name !== str_replace('_', ' ', Str::snake($attribute))) {
            return $name;
        }
        $parts = explode('.', $attribute);
        $line = collect($parts)->last(fn ($part) => ctype_digit((string) $part));
        $field = collect($parts)->last(fn ($part) => ! ctype_digit((string) $part)) ?? $attribute;
        $words = explode(' ', str_replace(['_', '-'], ' ', Str::snake($field)));
        if (count($words) > 1 && in_array(end($words), ['id', 'ids'], true)) {
            $many = array_pop($words) === 'ids';
            $words[] = $many ? Str::plural(array_pop($words)) : array_pop($words);
        }
        $words = implode(' ', array_map(fn ($word) => self::WORDS[$word] ?? $word, $words));

        return $line === null ? $words : $words.' on line '.((int) $line + 1);
    }
}
