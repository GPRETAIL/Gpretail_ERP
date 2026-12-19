<?php

namespace App\Support\Gst;

/**
 * The GST state codes the GST portal uses for place of supply ("33-Tamil Nadu"). The ERP's own state dropdown is a
 * per-shop list without these codes, so returns resolve a state by its code (from a GSTIN) or by its name.
 */
final class GstStates
{
    public const STATES = [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh',
        '05' => 'Uttarakhand', '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh',
        '10' => 'Bihar', '11' => 'Sikkim', '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur',
        '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal',
        '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka',
        '30' => 'Goa', '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands', '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh',
        '97' => 'Other Territory',
    ];

    /** Spellings shops commonly type that differ from the portal's name. */
    private const ALIASES = [
        'orissa' => '21', 'pondicherry' => '34', 'jammu & kashmir' => '01', 'j&k' => '01', 'tn' => '33',
        'andaman & nicobar islands' => '35', 'dadra and nagar haveli' => '26', 'daman and diu' => '26',
        'new delhi' => '07', 'nct of delhi' => '07', 'uttaranchal' => '05',
    ];

    public const GSTIN_PATTERN = '/^[0-9]{2}[A-Z0-9]{10}[0-9A-Z]Z[0-9A-Z]$/';

    /** The state code a valid GSTIN starts with, or null. */
    public static function fromGstin(?string $gstin): ?string
    {
        $gstin = strtoupper(trim((string) $gstin));

        return preg_match(self::GSTIN_PATTERN, $gstin) && isset(self::STATES[substr($gstin, 0, 2)]) ? substr($gstin, 0, 2) : null;
    }

    public static function isGstin(?string $gstin): bool
    {
        return self::fromGstin($gstin) !== null;
    }

    /** A code for a state name, a code ("33") or "33-Tamil Nadu"; null when it can't be matched. */
    public static function code(?string $state): ?string
    {
        $value = strtolower(trim((string) $state));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2})\b/', $value, $match)) {
            $code = str_pad($match[1], 2, '0', STR_PAD_LEFT);

            return isset(self::STATES[$code]) ? $code : null;
        }
        if (isset(self::ALIASES[$value])) {
            return self::ALIASES[$value];
        }
        foreach (self::STATES as $code => $name) {
            if (strtolower($name) === $value) {
                return $code;
            }
        }

        return null;
    }

    /** "33-Tamil Nadu", the portal's place-of-supply format. */
    public static function label(?string $code): ?string
    {
        return $code && isset(self::STATES[$code]) ? $code.'-'.self::STATES[$code] : null;
    }
}
