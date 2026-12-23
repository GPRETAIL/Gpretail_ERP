<?php

namespace App\Support;

/**
 * Sales > Print Formats > Document Invoices: the store's design for A4/A5 bills, dealer documents and customer orders,
 * kept inside the Sales Customisation settings. Only known choices are stored; the page that prints them applies the
 * same limits (frontend printing/utils/documentDesign.js).
 */
final class DocumentDesign
{
    private const TEMPLATES = ['general', 'glass', 'gst', 'classic', 'tally', 'indigo', 'emerald', 'sunset', 'landscape_dual', 'minimal'];

    private const FLAGS = [
        'header' => ['showMobile', 'showEmail', 'showGstin', 'showPan', 'showState'],
        'columns' => ['sn', 'item_code', 'hsn_sac', 'qty', 'rate', 'discount', 'taxable_amt', 'gst_rate', 'gst_amt'],
        'footer' => ['showTaxSummary', 'showHsnSummary', 'showInWords', 'showSavings', 'showBankDetails', 'showTerms', 'showSignatory', 'showCustomerSign'],
    ];

    private const BANK_FIELDS = ['bankName', 'accountNo', 'ifsc', 'branch', 'upiId'];

    /** @return array<string, mixed>|null null (or anything that is not a design) means "print the standard layout" */
    public static function sanitize(mixed $value): ?array
    {
        if (! is_array($value) || ! in_array($value['template'] ?? null, self::TEMPLATES, true)) {
            return null;
        }

        $clean = [
            'template' => $value['template'],
            'pageSize' => ($value['pageSize'] ?? null) === 'A5' ? 'A5' : 'A4',
            'orientation' => $value['template'] === 'landscape_dual' || ($value['orientation'] ?? null) === 'landscape' ? 'landscape' : 'portrait',
        ];
        if (is_string($value['accentColor'] ?? null) && preg_match('/^#[0-9a-f]{6}$/iD', $value['accentColor'])) {
            $clean['accentColor'] = $value['accentColor'];
        }

        $watermark = self::list($value, 'watermark');
        $clean['watermark'] = [
            'enabled' => ($watermark['enabled'] ?? false) === true,
            'text' => self::text($watermark['text'] ?? '', 40),
            'opacity' => self::number($watermark['opacity'] ?? null, 5, 40, 12),
        ];
        $margins = self::list($value, 'margins');
        foreach (['top', 'bottom', 'left', 'right'] as $side) {
            $clean['margins'][$side] = self::number($margins[$side] ?? null, 5, 40, 10);
        }
        foreach (self::FLAGS as $group => $keys) {
            $clean[$group] = array_filter(array_intersect_key(self::list($value, $group), array_flip($keys)), 'is_bool');
        }
        $footer = self::list($value, 'footer');
        $clean['footer']['termsText'] = self::text($footer['termsText'] ?? '', 1500);
        $bank = self::list($footer, 'bankDetails');
        foreach (self::BANK_FIELDS as $field) {
            $clean['footer']['bankDetails'][$field] = self::text($bank[$field] ?? '', 100);
        }

        return $clean;
    }

    /** @return array<string, mixed> */
    private static function list(array $value, string $key): array
    {
        return is_array($value[$key] ?? null) ? $value[$key] : [];
    }

    private static function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr($value, 0, $max) : '';
    }

    private static function number(mixed $value, int $min, int $max, int $default): float|int
    {
        return is_numeric($value) ? min($max, max($min, round((float) $value, 1))) : $default;
    }
}
