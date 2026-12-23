<?php

namespace App\Services\Settings;

use App\Models\HrDepartment;
use App\Models\Store;
use App\Services\Crm\CustomerAnalyser;
use App\Services\Crm\LoyaltyLedger;
use App\Services\Crm\LoyaltyTiers;
use App\Services\Hr\AttendanceService;
use App\Services\Hr\PayrollSetup;
use App\Services\Inventory\StockAuditService;
use App\Services\Messaging\MessagingSettings;
use Illuminate\Support\Arr;

/**
 * Settings > Application Settings: a store's settings gathered from where each one is kept. It only reads. Names,
 * explanations and standard values belong to the screens, which show them (features/settings/application).
 */
class ApplicationSettings
{
    /** The settings of each area that the page shows and SettingHistory follows. values() must take out anything secret listed here. */
    public const KEYS = [
        'sales' => ['billNumberReset', 'billNumberOverride', 'settlementNumberReset', 'settlementNumberOverride', 'saleSaveAs', 'posPaymentDialogVisible', 'paymentDialogPages',
            'posSalespersonScan', 'cashOpeningCheck', 'giftCreditRedeemVisible', 'creditNoteExpiryDays', 'voucherExpiryDays', 'couponRule', 'billingDateAfterClosing',
            'billingDateChangers', 'deliveryVerifyAll', 'reprintReasonAfter', 'reprintCopyLabels',
            'receiptWidthInches', 'receiptFormat', 'receiptFontFamily', 'printMode', 'posReceiptPrintCopies', 'showBarcodeOnBill', 'showBarcodeOnReturnSlip', 'receiptCodeType',
            'showDiscountOnReceipt', 'showTaxTableOnReceipt', 'paymentQrMode', 'thankYouMessage', 'documentDesign'],
        'warehouse' => ['allowSaleWithoutStock', 'codeType', 'printMode', 'labelFormat', 'labelWidthMm', 'labelHeightMm'],
        'invoice' => ['selling_percent', 'mrp_percent'],
        'audit' => ['approve_role', 'reason_required', 'blind', 'uncounted'],
        'loyalty' => ['enabled', 'spend_per_point', 'redeem_value', 'min_points', 'max_percent', 'expiry_months', 'otp_required', 'tiers'],
        'crm' => ['groups'],
        'attendance' => ['shift_start', 'late_cutoff', 'default_working_hour_id', 'lat', 'lng', 'radius_m', 'selfie_required'],
        'payroll' => ['pf.enabled', 'pf.employee_pct', 'pf.employer_pct', 'pf.cap_wages', 'pf.wage_ceiling', 'esi.enabled', 'esi.employee_pct', 'esi.employer_pct', 'esi.gross_limit',
            'pt', 'ot.multiplier', 'ot.hours_per_day', 'ot.requires_approval', 'batta.per_day', 'exit.notice_days', 'gratuity.enabled', 'gratuity.min_years', 'gratuity.days', 'gratuity.divisor', 'gratuity.cap'],
        'messaging' => MessagingSettings::CHANNELS,
        'backup' => ['schedule_enabled', 'schedule_frequency', 'schedule_time', 'schedule_day_of_week', 'schedule_day_of_month', 'storage_mode', 'encryption_password_encrypted',
            'retention_daily', 'retention_weekly', 'retention_monthly', 'auto_cleanup_enabled'],
    ];

    /** Areas kept as one document on the store itself. */
    public const STORE_COLUMNS = ['sales' => 'receipt_customization', 'warehouse' => 'barcode_customization', 'audit' => 'stock_audit_settings',
        'attendance' => 'attendance_settings', 'backup' => 'backup_settings'];

    public function __construct(
        private readonly StockAuditService $audits,
        private readonly LoyaltyLedger $loyalty,
        private readonly LoyaltyTiers $tiers,
        private readonly CustomerAnalyser $analyser,
        private readonly AttendanceService $attendance,
        private readonly PayrollSetup $payroll,
        private readonly MessagingSettings $messaging,
    ) {}

    /** The current values by area. A setting never saved is left out where only the screens know its standard value. */
    public function values(Store $store): array
    {
        $saved = fn (string $area) => Arr::only((array) $store->getAttribute(self::STORE_COLUMNS[$area]), self::KEYS[$area]);
        $sales = $saved('sales');
        $sales['documentDesign'] = ! empty($sales['documentDesign']);
        // The password itself never leaves: only whether scheduled backups are locked with one.
        $backup = Arr::except($saved('backup'), 'encryption_password_encrypted') + ['encrypted' => ! empty($store->backup_settings['encryption_password_encrypted'])];
        $payroll = $this->payroll->settings($store->id);
        $attendance = $this->attendance->settings($store->id);
        $attendance['default_working_hour'] = $attendance['default_working_hour_id']
            ? HrDepartment::withoutGlobalScopes()->where('configuration_type', 'working_hour')
                ->where(fn ($q) => $q->where('store_id', $store->id)->orWhereNull('store_id'))->whereKey($attendance['default_working_hour_id'])->value('name')
            : null;

        return [
            'sales' => $sales,
            'warehouse' => $saved('warehouse'),
            'invoice' => InvoiceMargins::stored(),
            'audit' => $this->audits->settings($store->id),
            'loyalty' => [...$this->loyalty->settings($store->id), 'tiers' => self::tierList($this->tiers->tiers($store->id))],
            'crm' => ['groups' => $this->analyser->rules($store->id)],
            'attendance' => $attendance,
            'payroll' => [...self::flat($payroll), 'pt_state' => PayrollSetup::PT_PRESETS[$payroll['pt']['state']]['name'] ?? $payroll['pt']['state']],
            'messaging' => array_map(fn ($channel) => $channel['enabled'], $this->messaging->forScreen($store->id)),
            'backup' => $backup,
        ];
    }

    /** Payroll settings by "section.name", as KEYS lists them. */
    public static function flat(array $payroll): array
    {
        return collect(self::KEYS['payroll'])->mapWithKeys(fn ($key) => [$key => Arr::get($payroll, $key)])->all();
    }

    /** @return list<array{name: string, min_spend: float, multiplier: float}> */
    public static function tierList(iterable $tiers): array
    {
        return collect($tiers)->map(fn ($tier) => ['name' => $tier['name'], 'min_spend' => (float) $tier['min_spend'], 'multiplier' => (float) $tier['multiplier']])
            ->sortBy('min_spend')->values()->all();
    }
}
