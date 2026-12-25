<?php

namespace App\Services\Tenancy;

use App\Models\User;
use Illuminate\Http\Request;

class BusinessPermissions
{
    private const MASTERS = ['BrandController', 'CategoryController', 'TaxController', 'SupplierController', 'AgentController', 'TransportController', 'CustomerController', 'EmployeeController', 'ProductController', 'ProductAttributeController', 'SizeController', 'HrConfigurationController', 'ItemController', 'LoyaltyController', 'CustomerAnalyserController', 'CustomerPriceController', 'ServiceController'];

    private const TRANSACTIONS = ['PosSaleController', 'PosReturnController', 'CustomerOrderController', 'DealerInvoiceController', 'PurchaseInvoiceController', 'PurchaseReturnController', 'DirectPurchaseController', 'InventoryEntryController', 'SalesApprovalController', 'StockOutwardController', 'SupplierPaymentController', 'SettlementController', 'CashRegisterController', 'TransportEntryController', 'BarcodeController', 'PurchaseOrderController', 'PosOfflineController', 'DeliveryController', 'DealerReceiptController', 'BillReprintController', 'LoyaltyRedeemController', 'GiftCreditController', 'GiftVoucherController', 'GiftCouponController'];

    private const ADMINISTRATION = ['ApplicationSettingsController', 'ChangeLogController', 'ThemeWorkspaceController', 'BackupController', 'SettingsController', 'ConfigurationController', 'CompanyController', 'StoreController', 'UserAccessController', 'StoreActivationController', 'SyncController', 'LoginSessionController', 'MessagingSettingsController', 'ReportScheduleController'];

    /** Dropdown lists the counter, CRM and HR screens load; every other configuration key (remote support, AI keys) stays admin-only. */
    private const MASTER_LIST_ACTIONS = ['storeType', 'showType', 'updateType', 'destroyType', 'bulkImport'];

    /** The lists on Masters > Configuration (not its Settings or Offline Client entries); anything else saved there, such as keys, stays admin-only. */
    private const MASTER_LISTS = ['additional_charges', 'address_type', 'agent_type', 'area_group_1', 'area_group_2', 'asset_types', 'auto_number', 'bank', 'bundle_rack', 'buyer_group', 'card_types', 'city', 'counter', 'country', 'courier_type', 'crm_sources', 'crm_visiting', 'customer_category', 'customer_group', 'delivery_location', 'discount_remark', 'district', 'document_import', 'document_type', 'expenses_type', 'food_counter', 'job_work_charge', 'lead_event', 'lead_priority', 'lead_status', 'loan_provider', 'location', 'po_type', 'prf_reason', 'priority', 'purchase_type', 'return_reason', 'sale_area', 'sale_reason', 'seasons', 'state', 'supplier_group', 'swipping_machine', 'tailoring_charge', 'tailoring_unit', 'tds_group', 'upi_provider', 'vendor', 'voucher_type'];

    public const LOOKUP_CONFIGURATIONS = ['city', 'state', 'country', 'location', 'bank', 'card_types', 'upi_provider', 'customer_category', 'sale_area', 'return_reason', 'vendor', 'agent_type', 'additional_charges', 'bundle_rack'];

    /** HRMS actions on the signed-in user's own record: their check-in and their leave (always allowed, like notifications). */
    private const HR_SELF_SERVICE = ['AttendanceController' => ['me', 'selfPunch'], 'LeaveApplicationController' => ['mine', 'store', 'cancel'], 'PayrollController' => ['mine', 'mySlip'], 'HrRequestController' => ['mine', 'store', 'cancel'],
        'StaffMoneyController' => ['mine', 'requestLoan', 'submitClaim', 'cancelLoan', 'cancelClaim', 'bill'], 'SeparationController' => ['mine', 'resign', 'withdraw'],
        'TaxDeclarationController' => ['mine', 'save', 'submit', 'uploadProof', 'proof']];

    /** HRMS setup and managing other people's attendance; reads stay 'read' and are narrowed to the user's team by HrScope. */
    private const HR_MANAGED = ['AttendanceController', 'HolidayController', 'LeaveTypeController', 'LeavePolicyController', 'RosterController', 'MovementController'];

    /** Salaries: only payroll roles see or change anyone's pay (an employee sees their own slips through HR_SELF_SERVICE). */
    private const PAYROLL = ['PayrollController', 'SalaryStructureController', 'PayrollSettingsController', 'PayrollReportController', 'AdditionalPayController', 'FinalSettlementController', 'TaxDeclarationController', 'IncomeTaxController'];

    /** Reads that expose purchase cost, margins, supplier dues or finance totals; the counter screens never call them. */
    private const COST_READS = ['SupplierPaymentController', 'FinanceDashboardController', 'PurchaseInvoiceController', 'PurchaseReturnController', 'DirectPurchaseController', 'InventoryEntryController', 'TransportEntryController', 'PurchaseOrderController', 'WarehouseReportController', 'WarehouseDashboardController', 'ProductPurchaseAnalyticsController', 'AnalyticalDashboardController', 'SalesReportController'];

    public function ability(Request $request): string
    {
        $controller = class_basename($request->route()?->getControllerClass() ?? '');
        $action = $request->route()?->getActionMethod() ?? '';
        if (in_array($controller, ['MobileAccessController', 'RemoteSupportController', 'RealtimeController', 'ClientErrorController'], true)) {
            return 'personal';
        }
        if ($controller === 'ApprovalController') {
            return match ($action) {
                'limits', 'status' => 'read',
                'myLimit', 'setPin' => 'personal',
                'updateLimits' => 'settings.manage',
                'requestApproval', 'pinApprove', 'withdraw' => 'sales.post',
                default => 'approvals.decide', // inbox, pendingCount, approve, reject
            };
        }
        $read = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
        if ($controller === 'AuthController') {
            // Every page reads the connector status and routing target (no sync_token); only saving it is admin work.
            if (in_array($action, ['localServerConfig', 'localServerConfigRuntime'], true)) {
                return 'read';
            }
            if (str_starts_with($action, 'localServer')) {
                return 'settings.manage';
            }

            return 'personal';
        }
        if ($controller === 'UserAccessController' && in_array($action, ['getTablePreferences', 'updateTablePreferences'], true)) {
            return 'personal';
        }
        if ($controller === 'UserAccessController' && $action === 'names') {
            return 'read'; // names only, for printer routing; the page check still applies
        }
        if ($this->isLookupRead($request)) {
            return 'read';
        }
        if ($this->isMasterListRead($request)) {
            // A whole Configuration list (every till, every reason) is master data: managers, or anyone given the Configuration page.
            // Cashiers read their own tills from auth/counter and the dropdown lookups above.
            return 'masters.write';
        }
        if ($this->isMasterListEdit($request)) {
            return $read ? 'read' : 'masters.write'; // Masters > Configuration lists (counter, location, floor and so on)
        }
        if ($controller === 'StockAuditController') {
            // Counting is floor work. Changing stock (or throwing counts away) is a supervisor's; the store may ask for a higher role.
            return $read ? 'read' : match ($action) {
                'saveSettings' => 'settings.manage',
                'approve', 'reverse', 'recount', 'decide', 'cancel' => 'stock.approve',
                default => 'stock.count',
            };
        }
        // Warehouse Customisation (label layout, print mode, sell-without-stock) is a store setting.
        if (! $read && $controller === 'WarehouseReportController' && $action === 'warehouseCustomization') {
            return 'settings.manage';
        }
        if (in_array($controller, self::ADMINISTRATION, true)) {
            if ($read && $controller === 'SettingsController' && in_array($action, ['salesCustomization', 'getTheme', 'listThemePresets', 'printerConfigsResolve', 'localPrinterMeta', 'localPrinterInstaller'], true)) {
                return 'read';
            }
            if ($read && in_array($controller, ['CompanyController', 'StoreController'], true) && in_array($action, ['index', 'show', 'subscriptionStatus'], true)) {
                return 'read';
            }

            return 'settings.manage';
        }
        if ($controller === 'PhoneUploadController') {
            return 'purchases.post'; // Upload from phone on the AI invoice page (the phone itself is not signed in).
        }
        if ($controller === 'InvoiceAiController') {
            return in_array($action, ['getEngineConfig', 'saveEngineConfig'], true) ? 'settings.manage' : 'purchases.post';
        }
        if ($this->isHrSelfService($request) || in_array($controller, ['StaffAppController', 'StaffAuthController', 'StaffCompanyController'], true)) {
            return 'personal'; // Only the signed-in employee's own data and team, and changing their own PIN.
        }
        if (in_array($controller, ['HrAnnouncementController', 'HrTicketController', 'HrDocumentController'], true)) {
            return $read ? 'hr.view' : 'hr.manage'; // HR's side of the staff app's Company part.
        }
        if ($controller === 'StaffAppSetupController') {
            return $read ? 'hr.view' : 'hr.manage';
        }
        if ($controller === 'StaffMoneyController' && ! $read) {
            // Deciding is a manager's approval; paying out, recovering and encashing are payroll work.
            return in_array($action, ['decideLoan', 'decideClaim'], true) ? 'approvals.decide' : 'payroll.manage';
        }
        if ($controller === 'SeparationController' && ! $read) {
            // Accepting a resignation is a manager's approval; recording, changing and relieving exits is HR work.
            return in_array($action, ['accept', 'reject'], true) ? 'approvals.decide' : 'hr.manage';
        }
        if (in_array($controller, self::PAYROLL, true)) {
            return $read ? 'payroll.view' : 'payroll.manage';
        }
        if ($controller === 'IncentiveController') {
            // What each salesperson earns is pay data: managers and accountants read it; a manager sets rules and approves.
            return $read ? 'costs.view' : ($action === 'approve' ? 'transactions.approve' : 'masters.write');
        }
        if (in_array($controller, ['LeaveApplicationController', 'HrRequestController'], true) && in_array($action, ['approve', 'reject'], true)
            || ($controller === 'OvertimeController' && $action === 'decide')) {
            return 'approvals.decide';
        }
        if (! $read && in_array($controller, self::HR_MANAGED, true)) {
            return 'hr.manage';
        }
        if (in_array($controller, ['AccountingController', 'OpeningBalanceController', 'GstReturnController'], true)) {
            // The books (profit, balances) are for managers and accountants, not every signed-in user.
            return $read ? 'accounts.view' : 'accounts.post';
        }
        if (str_contains(strtolower($action), 'export')) {
            return 'reports.export';
        }
        if ($read && in_array($controller, self::COST_READS, true)) {
            return 'costs.view';
        }
        // The employee list stays readable (trimmed to a directory, see EmployeeController); full records and documents are HR data.
        if ($read && $controller === 'EmployeeController' && in_array($action, ['show', 'groupedSummary', 'documentUrl'], true)) {
            return 'hr.view';
        }
        if ($read) {
            return 'read';
        }
        if (in_array($controller, ['NotificationController', 'NotificationPreferenceController', 'PushSubscriptionController', 'DashboardLayoutController'], true)) {
            return 'personal';
        }
        if (in_array($controller, self::MASTERS, true)) {
            return 'masters.write';
        }
        // Sales users raise approval requests; a manager, supervisor or admin decides them.
        if ($controller === 'SalesApprovalController') {
            return in_array($action, ['accept', 'reject'], true) ? 'approvals.decide' : 'sales.post';
        }
        if (in_array($controller, self::TRANSACTIONS, true)) {
            if ($request->method() === 'DELETE' || preg_match('/cancel|void|destroy|delete/i', $action)) {
                return 'transactions.delete';
            }
            if (preg_match('/approve|reject/i', $action)) {
                return 'transactions.approve';
            }

            // POS returns are a counter action (cashier preset allows them); refunds over the
            // user's limit are additionally gated by ApprovalService. A dealer invoice is a sale too.
            return in_array($controller, ['PosSaleController', 'PosOfflineController', 'PosReturnController', 'CustomerOrderController', 'CashRegisterController', 'DealerInvoiceController', 'DeliveryController', 'DealerReceiptController', 'BillReprintController', 'LoyaltyRedeemController', 'GiftCreditController', 'GiftVoucherController', 'GiftCouponController'], true) ? 'sales.post' : 'purchases.post';
        }

        return 'unassigned';
    }

    public function isHrSelfService(Request $request): bool
    {
        return in_array($request->route()?->getActionMethod(), self::HR_SELF_SERVICE[class_basename($request->route()?->getControllerClass() ?? '')] ?? [], true);
    }

    /** The Masters > Configuration screen's own lists; app settings and AI keys saved by key stay admin-only. */
    public function isMasterListEdit(Request $request): bool
    {
        return class_basename($request->route()?->getControllerClass() ?? '') === 'ConfigurationController'
            && in_array($request->route()?->getActionMethod(), self::MASTER_LIST_ACTIONS, true)
            && in_array(strtolower(str_replace('-', '_', (string) $request->route('type'))), self::MASTER_LISTS, true);
    }

    /**
     * Settings work a page tick never unlocks, only an admin role: giving permissions (users, approval limits),
     * restoring or taking out the whole database, and anything holding keys or passwords.
     */
    public function isAdminOnly(Request $request): bool
    {
        $action = $request->route()?->getActionMethod() ?? '';

        return match (class_basename($request->route()?->getControllerClass() ?? '')) {
            'UserAccessController', 'ConfigurationController', 'InvoiceAiController', 'MessagingSettingsController' => true,
            'ApprovalController' => $action === 'updateLimits',
            'StockAuditController' => $action === 'saveSettings', // who may approve a stock audit
            'AuthController' => str_starts_with($action, 'localServer'),
            'BackupController' => in_array($action, ['restore', 'import', 'download', 'settings', 'cloudTest'], true),
            default => false,
        };
    }

    /** Opening one of the Masters > Configuration lists: GET configurations/{key} for a listed key, or the Counter list's own route. */
    public function isMasterListRead(Request $request): bool
    {
        if (! in_array($request->method(), ['GET', 'HEAD'], true) || class_basename($request->route()?->getControllerClass() ?? '') !== 'ConfigurationController') {
            return false;
        }
        $action = $request->route()?->getActionMethod();

        return $action === 'getCounters'
            || ($action === 'show' && in_array(strtolower(str_replace('-', '_', (string) $request->route('key'))), self::MASTER_LISTS, true));
    }

    public function isLookupRead(Request $request): bool
    {
        return in_array($request->method(), ['GET', 'HEAD'], true)
            && class_basename($request->route()?->getControllerClass() ?? '') === 'ConfigurationController'
            && $request->route()?->getActionMethod() === 'show'
            && in_array(strtolower(str_replace('-', '_', (string) $request->route('key'))), self::LOOKUP_CONFIGURATIONS, true);
    }

    public function allows(User $user, string $ability, bool $trustedReplay = false): bool
    {
        if ($user->role === 'sync_system') {
            return $trustedReplay && in_array($ability, ['masters.write', 'sales.post', 'purchases.post', 'transactions.approve', 'transactions.delete', 'stock.count', 'stock.approve'], true);
        }
        if (! $user->is_active || $ability === 'unassigned') {
            return false;
        }
        if (in_array($user->role, ['admin', 'super_admin'], true)) {
            return true;
        }
        $grants = [
            'manager' => ['read', 'personal', 'masters.write', 'sales.post', 'purchases.post', 'transactions.approve', 'transactions.delete', 'reports.export', 'approvals.decide', 'accounts.view', 'accounts.post', 'costs.view', 'hr.view', 'hr.manage', 'payroll.view', 'payroll.manage', 'stock.count', 'stock.approve'],
            'accountant' => ['read', 'personal', 'reports.export', 'accounts.view', 'accounts.post', 'costs.view', 'hr.view', 'payroll.view'],
            // Floor supervisor: a cashier who can also approve discounts/refunds within their limit.
            'supervisor' => ['read', 'personal', 'sales.post', 'approvals.decide', 'stock.count', 'stock.approve'],
            'cashier' => ['read', 'personal', 'sales.post'],
            'sales' => ['read', 'personal', 'sales.post'],
            'warehouse' => ['read', 'personal', 'purchases.post', 'costs.view', 'stock.count'],
            'user' => ['read', 'personal'],
            'staff' => ['read', 'personal'],
            // Everything beyond their own account and reading comes from the pages ticked for the user.
            'store_user' => ['read', 'personal'],
            'warehouse_user' => ['read', 'personal'],
        ];

        return in_array($ability, $grants[$user->role] ?? [], true);
    }
}
