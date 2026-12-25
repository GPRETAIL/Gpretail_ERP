<?php

namespace App\Services\Tenancy;

use App\Models\PlatformActivation;
use App\Models\Store;
use App\Models\User;
use App\Services\Hr\StaffAppAccess;
use App\Services\Platform\StoreLicenceVerifier;
use Illuminate\Http\Request;

class MobileAccess
{
    public const MODULES = ['dashboard', 'sales', 'warehouse', 'masters', 'crm', 'finance', 'store', 'analytical', 'hrms', 'settings'];

    public const ACTIONS = ['view', 'add', 'edit', 'delete', 'approve', 'export'];

    public const SCREENS = [
        'dashboard' => '/dashboard/overview', 'sales' => '/sales/pos-sales', 'create_invoice' => '/sales/pos-sales',
        'purchase' => '/warehouse/invoice', 'purchase_summary' => '/warehouse/reports',
        'inventory_summary' => '/warehouse/dashboard',
        'returns' => '/sales/pos-sales-return', 'inventory' => '/masters/product', 'product_details' => '/masters/product',
        'customers' => '/crm/customer', 'suppliers' => '/masters/supplier', 'supplier_dues' => '/finance/supplier-payment',
        'dealer_dues' => '/sales/dealer-receipt', 'dealer_invoices' => '/sales/dealer-invoice',
        'attendance' => '/hrms/employee-in-out', 'leave' => '/hrms/leave', 'approvals' => '/sales/sales-on-approval',
        'fast_moving' => '/dashboard/analytical', 'sales_summary' => '/sales/reports',
        'reports' => '/dashboard/analytical', 'report_profit_loss' => '/dashboard/analytical',
        'report_gst' => '/dashboard/analytical', 'report_receivables' => '/finance/dashboard',
        'add_product' => '/masters/product', 'new_purchase' => '/warehouse/direct-purchase', 'scan_invoice' => '/warehouse/invoice',
        'business_profile' => '/settings/company', 'business_profile_edit' => '/settings/company',
        'lr_entry' => '/warehouse/transport-entry', 'invoice_entry' => '/warehouse/invoice', 'inventory_entry' => '/warehouse/inventory-entry',
        'barcodes' => '/warehouse/barcode',
    ];

    /**
     * Screens that change records: the action the user needs on the page, the lists the screen picks from (view), and
     * for the newer screens the role ability the save needs, so a screen is not offered when the save would be refused.
     * Any other screen needs "view" on its page.
     */
    private const SCREEN_ACTIONS = [
        'create_invoice' => ['add', ['/crm/customer', '/masters/product']],
        'add_product' => ['add', [], 'masters.write'],
        'new_purchase' => ['add', ['/masters/supplier', '/masters/product'], 'purchases.post'],
        'scan_invoice' => ['add', ['/masters/supplier', '/masters/product'], 'purchases.post'],
        'business_profile_edit' => ['edit', [], 'settings.manage'],
        'lr_entry' => ['add', ['/masters/supplier'], 'purchases.post'],
        'invoice_entry' => ['add', ['/masters/supplier', '/warehouse/transport-entry'], 'purchases.post'],
        'inventory_entry' => ['add', ['/warehouse/transport-entry', '/warehouse/invoice', '/masters/product'], 'purchases.post'],
        'barcodes' => ['add', [], 'purchases.post'],
    ];

    private const PAGES = [
        'DashboardController' => '/dashboard/overview', 'DashboardLayoutController' => '/dashboard/overview',
        'PosSaleController' => '/sales/pos-sales', 'PosReturnController' => '/sales/pos-sales-return',
        'DealerInvoiceController' => '/sales/dealer-invoice', 'SalesApprovalController' => '/sales/sales-on-approval', 'DeliveryController' => '/sales/delivery', 'IncentiveController' => '/finance/incentive-report', 'DealerReceiptController' => '/sales/dealer-receipt', 'BillReprintController' => '/sales/bill-reprint', 'LoyaltyRedeemController' => '/sales/pos-sales', 'GiftCreditController' => '/sales/pos-sales', 'GiftVoucherController' => '/crm/gift-voucher', 'GiftCouponController' => '/crm/gift-coupon', 'MessagingSettingsController' => '/settings/messaging', 'ReportScheduleController' => '/settings/scheduler',
        'SalesDashboardController' => '/sales/pos-sales', 'SalesReportController' => '/sales/reports',
        'SettlementController' => '/sales/settlement', 'CashRegisterController' => '/sales/cash-opening',
        'PurchaseInvoiceController' => '/warehouse/invoice', 'PurchaseReturnController' => '/warehouse/purchase-return',
        'DirectPurchaseController' => '/warehouse/direct-purchase', 'InventoryEntryController' => '/warehouse/inventory-entry',
        'StockAuditController' => '/store/physical-stock-audit', 'StockOutwardController' => '/warehouse/stock-outward',
        'WarehouseReportController' => '/warehouse/reports', 'WarehouseDashboardController' => '/warehouse/dashboard',
        'TransportEntryController' => '/warehouse/transport-entry', 'InvoiceAiController' => '/warehouse/invoice', 'PhoneUploadController' => '/warehouse/invoice', 'BarcodeController' => '/warehouse/barcode',
        'ProductController' => '/masters/product', 'ItemController' => '/masters/item', 'LookupController' => '/masters/product', 'ServiceController' => '/masters/product',
        'BrandController' => '/masters/brand', 'CategoryController' => '/masters/product-attributes', 'TaxController' => '/masters/tax',
        // Sizes, size groups, attributes and categories are all kept on the Product Attributes page.
        'SizeController' => '/masters/product-attributes', 'ProductAttributeController' => '/masters/product-attributes',
        'SupplierController' => '/masters/supplier', 'AgentController' => '/masters/agent', 'TransportController' => '/masters/transport',
        'CustomerController' => '/crm/customer', 'CustomerPriceController' => '/crm/customer', 'CustomerOrderController' => '/crm/customer-orders',
        'CrmDashboardController' => '/crm/customer', 'LoyaltyController' => '/crm/loyalty-management', 'CustomerAnalyserController' => '/crm/analyser',
        'FinanceDashboardController' => '/finance/dashboard', 'HrDashboardController' => '/hrms/dashboard', 'SupplierPaymentController' => '/finance/supplier-payment',
        'AnalyticalDashboardController' => '/dashboard/analytical', 'ProductPurchaseAnalyticsController' => '/dashboard/analytical',
        'AttendanceController' => '/hrms/employee-in-out', 'EmployeeController' => '/hrms/employee', 'HrConfigurationController' => '/hrms/hr-configuration',
        'HolidayController' => '/hrms/holidays', 'LeaveTypeController' => '/hrms/leave-setup', 'LeavePolicyController' => '/hrms/leave-setup',
        'LeaveApplicationController' => '/hrms/leave',
        'RosterController' => '/hrms/shift-roster', 'OvertimeController' => '/hrms/ot-approvals', 'HrRequestController' => '/hrms/request-approvals',
        'MovementController' => '/hrms/movements', 'FinalSettlementController' => '/hrms/settlements', 'IncomeTaxController' => '/hrms/income-tax',
        'PayrollController' => '/hrms/salary-management', 'SalaryStructureController' => '/hrms/salary-structures',
        'PayrollSettingsController' => '/hrms/payroll-settings', 'PayrollReportController' => '/hrms/payroll-reports', 'AdditionalPayController' => '/hrms/additional-pay',
        'StoreDashboardController' => '/dashboard/store', 'MastersDashboardController' => '/masters/product',
        'ApplicationSettingsController' => '/settings/application-settings', 'SettingsController' => '/settings/application-settings', 'SettingsDashboardController' => '/settings/application-settings',
        'ConfigurationController' => '/settings/application-settings', 'BackupController' => '/settings/backup', 'ChangeLogController' => '/settings/change-log',
        'StoreController' => '/settings/company', 'UserAccessController' => '/settings/company',
        'ItemLocatorController' => '/sales/stock-item-locator', 'StaffAppSetupController' => '/hrms/staff-app',
        'HrAnnouncementController' => '/hrms/announcements', 'HrTicketController' => '/hrms/helpdesk', 'HrDocumentController' => '/hrms/documents',
    ];

    public function tenantAdmin(User $user): bool
    {
        if ($user->role !== 'admin' || $user->store_id || ! $user->platform_company_code) {
            return false;
        }

        return app(StoreContext::class)->authFields($user)['is_tenant_admin'];
    }

    public function isMobile(Request $request): bool
    {
        return in_array('client:mobile', $request->user()?->currentAccessToken()->abilities ?? [], true);
    }

    public function canLogin(User $user, string $client): bool
    {
        return $this->tenantAdmin($user) || (bool) ($client === 'mobile' ? $user->mobile_access : $user->web_access);
    }

    public function storeStatus(User $user, Store $store): array
    {
        $licence = app(StoreLicenceVerifier::class)->verify($store);
        $entitlements = $licence['claims']['entitlements'] ?? [];
        $code = ! $this->canLogin($user, 'mobile') ? 'MOBILE_USER_ACCESS_DENIED'
            : (! $store->is_active || ! $licence['ok'] ? 'STORE_SUBSCRIPTION_REQUIRED'
                : (($entitlements['channels']['mobile'] ?? false) !== true ? 'MOBILE_SUBSCRIPTION_REQUIRED' : null));
        $screens = [];
        if ($code === null) {
            foreach (self::SCREENS as $screen => $path) {
                [$action, $picks, $ability] = (self::SCREEN_ACTIONS[$screen] ?? ['view', []]) + [2 => null];
                if ($ability && ! app(BusinessPermissions::class)->allows($user, $ability)) {
                    continue;
                }
                if ($this->pathAllowed($user, $entitlements, $path, $action)) {
                    foreach ($picks as $picked) {
                        if (! $this->pathAllowed($user, $entitlements, $picked, 'view')) {
                            continue 2;
                        }
                    }
                    $screens[] = $screen;
                }
            }
            // Everyone's own check-in and leave (the team views inside are narrowed by HrScope on the server).
            $screens = array_values(array_unique(array_merge($screens, ['modules', 'settings', 'attendance', 'leave', 'payslips', 'claims', 'tax'])));
        }

        return ['id' => $store->id, 'name' => $store->name, 'code' => $store->code, 'allowed' => $code === null,
            'reason' => $code, 'plan' => $store->platform_subscription['plan_name'] ?? null,
            'expires_at' => $store->platform_active_till?->toIso8601String(),
            'renewal_due' => $store->platform_active_till?->between(now(), now()->addDays(7)) ?? false,
            'offline_until' => $licence['claims']['offline_until'] ?? null, 'screens' => $screens,
            'mobile_entitled' => $licence['ok'] && ($entitlements['channels']['mobile'] ?? false) === true,
            'action_limits' => $licence['ok'] ? $this->actionLimits($entitlements) : [],
            'sections' => $licence['ok'] ? ($entitlements['sections'] ?? []) : []];
    }

    /**
     * "All stores" on the mobile app: a read with no store chosen covers only the user's stores whose subscription
     * includes mobile and allows this screen. Saving still needs one store (ResolveStoreContext refuses it).
     */
    private function authorizeAllStores(Request $request, User $user, ?string $page, string $controller): ?array
    {
        if (! $page && $controller !== 'NotificationController') {
            return ['code' => 'MODULE_ACCESS_DENIED', 'message' => 'This API is not available to mobile sessions.'];
        }
        $inScope = array_map('intval', (array) $request->attributes->get('store_context_ids', []));
        $mobileStores = 0;
        $ids = [];
        foreach (app(StoreContext::class)->stores($user) as $store) {
            if (! in_array((int) $store->id, $inScope, true) || ! $this->storeStatus($user, $store)['allowed']) {
                continue;
            }
            $mobileStores++;
            if (! $page || $this->pathAllowed($user, app(StoreLicenceVerifier::class)->verify($store)['claims']['entitlements'] ?? [], $page, 'view')) {
                $ids[] = (int) $store->id;
            }
        }
        if (! $mobileStores) {
            return ['code' => 'STORE_SELECTION_REQUIRED', 'message' => 'Select one assigned store to use the mobile app.'];
        }
        if (! $ids) {
            return ['code' => 'MODULE_ACCESS_DENIED', 'message' => 'Your subscription or user permissions do not allow this module or action.'];
        }
        $request->attributes->set('store_context_ids', $ids);

        return null;
    }

    public function pathAllowed(User $user, array $entitlements, string $path, string $action): bool
    {
        if (! app(PagePermissions::class)->allows($user, $path, $action)) {
            return false;
        }
        $module = explode('/', trim($path, '/'))[0];
        $section = $entitlements['sections'][$module] ?? null;
        if ($section !== 'all' && (! is_array($section) || ! in_array($path, $section, true))) {
            return false;
        }
        $actions = $entitlements['actions'][$path] ?? null;
        if (is_array($actions) && (($actions['view'] ?? false) !== true
            || ($actions[$action] ?? false) !== true)) {
            return false;
        }

        return $this->userAllows($user, $module, $action);
    }

    private function actionLimits(array $entitlements): array
    {
        $limits = [];
        foreach ($entitlements['sections'] ?? [] as $module => $section) {
            foreach (self::ACTIONS as $action) {
                $limits[$module][$action] = $section === 'all';
                foreach (is_array($section) ? $section : [] as $path) {
                    $grant = $entitlements['actions'][$path] ?? null;
                    $limits[$module][$action] = $limits[$module][$action] || $grant === null
                        || (($grant['view'] ?? false) === true && ($grant[$action] ?? false) === true);
                }
            }
        }

        return $limits;
    }

    public function userAllows(User $user, string $module, string $action): bool
    {
        $grants = $user->module_permissions;

        return $grants === null || (($grants[$module]['view'] ?? false) === true && ($grants[$module][$action] ?? false) === true);
    }

    /** Controllers that serve several pages: action => page. */
    private const ACTION_PAGES = ['PosOfflineController' => [
        // Reviewing offline bills is the Offline Bills page; the series and catalog the till uses offline belong to POS Sale.
        'review' => '/sales/offline-bills', 'markReviewed' => '/sales/offline-bills',
    ], 'StaffMoneyController' => [
        'loans' => '/hrms/loans', 'decideLoan' => '/hrms/loans', 'disburse' => '/hrms/loans', 'skipMonth' => '/hrms/loans', 'repay' => '/hrms/loans', 'recoveries' => '/hrms/loans',
        'claims' => '/hrms/expense-claims', 'decideClaim' => '/hrms/expense-claims', 'payClaim' => '/hrms/expense-claims',
        'encashments' => '/hrms/leave-encashment', 'encash' => '/hrms/leave-encashment', 'cancelEncashment' => '/hrms/leave-encashment',
    ], 'SeparationController' => [
        'index' => '/hrms/exits', 'accept' => '/hrms/exits', 'reject' => '/hrms/exits', 'record' => '/hrms/exits', 'amend' => '/hrms/exits',
        'interview' => '/hrms/exits', 'relieve' => '/hrms/exits', 'report' => '/hrms/exits',
    ], 'SettingsController' => [
        // Each settings action belongs to its own page, not to Application Settings.
        'localPrinterInstaller' => '/settings/printing-configuration', 'localPrinterMeta' => '/settings/printing-configuration',
        'printerConfigsResolve' => '/settings/printing-configuration', 'salesCustomization' => '/sales/customisation',
        'show' => '/hrms/payroll-settings', 'update' => '/hrms/payroll-settings',
    ], 'ConfigurationController' => [
        'storeType' => '/masters/configuration', 'showType' => '/masters/configuration', 'updateType' => '/masters/configuration',
        'destroyType' => '/masters/configuration', 'bulkImport' => '/masters/configuration',
    ], 'UserAccessController' => [
        'names' => '/settings/printing-configuration', // picking a user for printer routing
    ], 'TaxDeclarationController' => [
        'index' => '/hrms/income-tax', 'show' => '/hrms/income-tax', 'saveFor' => '/hrms/income-tax', 'verify' => '/hrms/income-tax', 'lock' => '/hrms/income-tax',
    ]];

    /** Where a controller in ACTION_PAGES sends the actions it does not list (the employee's own page). */
    private const OWN_PAGES = ['SettingsController' => '/settings/application-settings', 'ConfigurationController' => '/settings/application-settings', 'UserAccessController' => '/settings/company', 'PosOfflineController' => '/sales/pos-sales', 'StaffMoneyController' => '/hrms/my-claims', 'SeparationController' => '/hrms/my-resignation', 'TaxDeclarationController' => '/hrms/my-tax'];

    public function page(Request $request): ?string
    {
        $controller = class_basename($request->route()?->getControllerClass() ?? '');
        if (app(BusinessPermissions::class)->isMasterListRead($request)) {
            return '/masters/configuration'; // Opening a Configuration list (Counter, Sale Reason, ...) is that page, not Application Settings.
        }
        if (isset(self::ACTION_PAGES[$controller])) {
            return self::ACTION_PAGES[$controller][$request->route()?->getActionMethod()] ?? self::OWN_PAGES[$controller];
        }

        return self::PAGES[class_basename($request->route()?->getControllerClass() ?? '')] ?? null;
    }

    public function action(Request $request): string
    {
        $method = $request->route()?->getActionMethod() ?? '';
        if (preg_match('/export/i', $method)) {
            return 'export';
        }
        if (preg_match('/approve|reject/i', $method)) {
            return 'approve';
        }
        if ($request->method() === 'DELETE' || preg_match('/cancel|void|destroy|delete/i', $method)) {
            return 'delete';
        }

        return match ($request->method()) {
            'GET', 'HEAD', 'OPTIONS' => 'view', 'POST' => 'add', default => 'edit'
        };
    }

    public function authorize(Request $request): ?array
    {
        if (StaffAppAccess::isStaffToken($request)) {
            // The staff app (/hr): only the employee's own HR and approvals, whatever else the login may do.
            return app(StaffAppAccess::class)->refusal($request);
        }
        $user = $request->user();
        $controller = class_basename($request->route()?->getControllerClass() ?? '');
        if (in_array($controller, ['AuthController', 'MobileAccessController', 'StoreActivationController'], true)
            || ($controller === 'UserAccessController' && in_array($request->route()?->getActionMethod(), ['clientAccess', 'getTablePreferences', 'updateTablePreferences'], true))) {
            return null;
        }
        $mobile = $this->isMobile($request);
        if (! $this->canLogin($user, $mobile ? 'mobile' : 'web')) {
            return ['code' => 'CLIENT_ACCESS_DENIED', 'message' => 'Your administrator has disabled this sign-in channel.'];
        }
        if (in_array($controller, ['NotificationController', 'NotificationPreferenceController', 'PushSubscriptionController', 'RemoteSupportController', 'ClientErrorController'], true)) {
            // Support is a shared account service, including when a mobile token is used on the website.
            // Its controller still enforces the deployment/company and requester identity.
            return null;
        }
        if (app(BusinessPermissions::class)->isHrSelfService($request)) {
            return null; // Your own check-in and leave, from any client, whatever pages you were given.
        }
        if (app(BusinessPermissions::class)->isLookupRead($request)) {
            return null; // Dropdown lists belong to every screen, not to the Settings page they are mapped to.
        }
        if ($controller === 'SettingsController' && in_array($request->method(), ['GET', 'HEAD'], true)
            && in_array($request->route()?->getActionMethod(), ['salesCustomization', 'localPrinterMeta', 'printerConfigsResolve'], true)) {
            return null; // Every bill print reads the receipt settings and printer routing, whatever pages the user was given.
        }
        if ($controller === 'ThemeWorkspaceController' || ($controller === 'SettingsController' && in_array($request->route()?->getActionMethod(), ['getTheme', 'updateTheme', 'listThemePresets', 'saveThemePreset', 'applyThemePreset', 'deleteThemePreset'], true))) {
            return null; // Controller enforces theme administration; business licences remain separate.
        }
        $page = $this->page($request);
        $ownMetadata = in_array($controller, ['StoreController', 'CompanyController'], true)
            && in_array($request->route()?->getActionMethod(), ['index', 'show', 'subscriptionStatus'], true)
            && in_array($request->method(), ['GET', 'HEAD'], true);
        if ($controller === 'DashboardLayoutController' || $ownMetadata) {
            return null;
        }
        if ($page && ! app(PagePermissions::class)->allows($user, $page, $this->action($request))) {
            return ['code' => 'PAGE_ACCESS_DENIED', 'message' => 'Your assigned page permissions do not allow this action.'];
        }
        if ($mobile) {
            $id = $request->attributes->get('store_context_id');
            if (! $id && in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                return $this->authorizeAllStores($request, $user, $page, $controller);
            }
            $store = $id ? app(StoreContext::class)->available($user)->find($id) : null;
            if (! $store) {
                return ['code' => 'STORE_SELECTION_REQUIRED', 'message' => 'Select one assigned store to use the mobile app.'];
            }
            $status = $this->storeStatus($user, $store);
            if (! $status['allowed']) {
                return ['code' => $status['reason'], 'message' => 'Mobile access requires an active store subscription that includes mobile, and administrator approval.'];
            }
            if ($page && ! $this->pathAllowed($user, app(StoreLicenceVerifier::class)->verify($store)['claims']['entitlements'] ?? [], $page, $this->action($request))) {
                return ['code' => 'MODULE_ACCESS_DENIED', 'message' => 'Your subscription or user permissions do not allow this module or action.'];
            }
            if (! $page && $controller !== 'NotificationController') {
                return ['code' => 'MODULE_ACCESS_DENIED', 'message' => 'This API is not available to mobile sessions.'];
            }
        } elseif ($page && ($user->module_permissions !== null || $user->page_permissions !== null)) {
            $selected = $request->attributes->get('store_context_id');
            $stores = app(StoreContext::class)->available($user)->whereIn('id', $request->attributes->get('store_context_ids', []))->get();
            $allowed = $stores->filter(function ($store) use ($user, $page, $request) {
                if (! $store->is_active) {
                    return false;
                }
                if (! $store->platform_store_id && ! PlatformActivation::current()?->activated) {
                    return $this->userAllows($user, explode('/', trim($page, '/'))[0], $this->action($request));
                }
                $licence = app(StoreLicenceVerifier::class)->verify($store);

                return $licence['ok'] && $this->pathAllowed($user, $licence['claims']['entitlements'] ?? [], $page, $this->action($request));
            });
            if ($allowed->isEmpty() || ($selected && ! $allowed->contains('id', $selected))) {
                return ['code' => 'MODULE_ACCESS_DENIED', 'message' => 'Your subscription or user permissions do not allow this module or action.'];
            }
            // Combined read views aggregate only stores permitted for this page and subscription.
            $request->attributes->set('store_context_ids', $allowed->pluck('id')->all());
        }

        return null;
    }
}
