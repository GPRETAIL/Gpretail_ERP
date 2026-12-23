<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\PrinterConfig;
use App\Models\Store;
use App\Models\StoreLocalNode;
use App\Services\Platform\RegisteredServerProbe;
use App\Services\Sales\CashRegisterService;
use App\Services\Sales\GiftCreditService;
use App\Services\Tenancy\StoreContext;
use App\Support\DocumentDesign;
use App\Support\EmployeeStickerSize;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SettingsController extends Controller
{
    // Printer Configs Resolve
    public function printerConfigsResolve(Request $request)
    {
        $storeId = $this->resolveStoreId($request, 1);
        $config = PrinterConfig::where('store_id', $storeId)->where('is_default', true)->first();

        return response()->json([
            'success' => true,
            'data' => [
                'printer_name' => $config->name ?? 'POS Thermal Printer',
                'printer_type' => $config->printer_type ?? 'THERMAL',
                'paper_size' => $config->paper_size ?? '80mm',
                'header_text' => $config->header_text ?? Store::find($storeId)->name ?? 'Vynerix',
                'footer_text' => $config->footer_text ?? 'Thank you for shopping with us!',
            ],
        ]);
    }

    // Local Printer Service
    public function localPrinterMeta(Request $request)
    {
        return response()->json([
            'success' => true,
            'data' => [
                'fileName' => 'vynerix-printer-connector.zip',
                'type' => 'ZIP Archive',
                'installHint' => 'Extract ZIP and run run.bat on Windows or run.sh on macOS/Linux. Select printers in terminal for silent printing.',
                'service_running' => false,
                'version' => '2.1.0',
                'platform' => PHP_OS_FAMILY,
            ],
        ]);
    }

    /** "https://host[:port]" of a site address, or null when it is not a web address. */
    private static function siteOrigin(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }

        return strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    public function localPrinterInstaller(Request $request)
    {
        $connectorDir = resource_path('printer-connector');
        $tempZipPath = storage_path('app/'.uniqid('erp-printer-connector-', true).'.zip');

        if (! is_dir(storage_path('app'))) {
            @mkdir(storage_path('app'), 0755, true);
        }

        $zip = new \ZipArchive;
        if ($zip->open($tempZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true) {
            if (is_dir($connectorDir)) {
                $files = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($connectorDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::LEAVES_ONLY
                );

                foreach ($files as $file) {
                    if (! $file->isDir()) {
                        $filePath = $file->getRealPath();
                        $relativePath = substr($filePath, strlen($connectorDir) + 1);
                        $relativePath = str_replace('\\', '/', $relativePath);
                        if ($file->isLink() || str_contains('/'.$relativePath, '/node_modules/') || basename($relativePath) === 'printer_config.json' || str_ends_with(strtolower($relativePath), '.log')) {
                            continue;
                        }
                        $zip->addFile($filePath, $relativePath);
                    }
                }
                // The connector only answers web pages from trusted sites: trust the one this copy was downloaded from.
                $sites = array_values(array_unique(array_filter([
                    self::siteOrigin($request->getSchemeAndHttpHost()),
                    self::siteOrigin((string) config('app.url')),
                ])));
                $zip->addFromString('trusted_sites.json', json_encode(['origins' => $sites], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                // Fallback default readme
                $zip->addFromString('README.txt', "Vynerix Silent Printer Connector\nRun node server.js on port 5001");
            }
            $zip->close();
        }

        if (! file_exists($tempZipPath)) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create connector archive.',
            ], 500);
        }

        return response()->download($tempZipPath, 'vynerix-printer-connector.zip', [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="vynerix-printer-connector.zip"',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ])->deleteFileAfterSend(true);
    }

    // Local Server Config Test — real cross-origin probe of the store's local install,
    // done server-side (not trusted to the browser) so the result reflects what the
    // cloud can actually reach, not just what the admin's own browser can reach.
    public function localServerTest(Request $request)
    {
        return $this->probeServer($request, true);
    }

    public function cloudServerTest(Request $request)
    {
        return $this->probeServer($request, false);
    }

    private function probeServer(Request $request, bool $local)
    {
        abort_unless(in_array($request->user()?->role, ['admin', 'super_admin'], true), 403);
        $storeId = (int) $request->attributes->get('store_context_id', 0);
        abort_unless($storeId > 0, 422, 'Select a store first.');
        $node = StoreLocalNode::where('store_id', $storeId)->first();
        abort_unless($node, 422, 'Save the server URLs before testing the connection.');
        $key = $local ? 'local_server_url' : 'cloud_server_url';
        $request->validate([$key => 'nullable|string|max:2048']);
        $started = microtime(true);
        $registered = (string) ($node->{$key} ?: (! $local ? config('sync.cloud_api_base_url') : ''));
        $requested = trim((string) $request->input($key, ''));
        if (! $local) {
            $registered = preg_replace('~/api/?$~', '', $registered);
            $requested = preg_replace('~/api/?$~', '', $requested);
        }
        $result = app(RegisteredServerProbe::class)->check($registered, $requested, $local);
        $healthy = $result['healthy'];
        if ($local) {
            $node->update(['local_healthy' => $healthy, 'last_health_check_at' => now()]);
        }

        return response()->json(['success' => $healthy, 'message' => $result['message'] ?? ($healthy ? 'Server is reachable and healthy.' : 'Server did not report healthy.'), 'data' => ['status' => $healthy ? 'ONLINE' : (! empty($result['reachable']) ? 'SETUP_REQUIRED' : 'OFFLINE'), 'latency' => (int) ((microtime(true) - $started) * 1000).'ms']]);
    }

    // Sales Customization
    /**
     * Receipt layout customization (fonts, columns, messages, etc.) set on
     * the Sales > Customisation page. Keyed by store (the frontend calls
     * this "company"), stored as one JSON blob on stores.receipt_customization
     * - every POS screen fetches this on load to sync its localStorage
     * cache, so returning the wrong shape here doesn't just fail to save,
     * it actively resets the cached customization back to defaults.
     */
    public function salesCustomization(Request $request)
    {
        $storeId = $this->resolveStoreId($request, null);

        if ($request->isMethod('post') || $request->isMethod('put')) {
            $request->validate(['settingsSection' => ['sometimes', 'in:sales,receipt,documents']]);
            if (! $storeId) {
                return response()->json(['success' => false, 'message' => 'companyId is required'], 422);
            }

            $store = app(StoreContext::class)->available($request->user())->find($storeId);
            if (! $store) {
                return response()->json(['success' => false, 'message' => 'Store not found'], 404);
            }

            $data = DB::transaction(function () use ($request, $store) {
                $locked = Store::whereKey($store->id)->lockForUpdate()->firstOrFail();
                $incoming = $request->except(['companyId', 'company_id', 'settingsSection']);
                if ($request->has('settingsSection')) {
                    $salesKeys = ['billNumberReset', 'billNumberOverride', 'settlementNumberReset', 'settlementNumberOverride', 'saleSaveAs', 'posPaymentDialogVisible', 'posSalespersonScan', 'deliveryVerifyAll', 'billingDateAfterClosing', 'billingDateChangers', 'reprintReasonAfter', 'reprintCopyLabels', 'requireCashOpening', 'cashOpeningCheck', 'creditNoteExpiryDays', 'voucherExpiryDays', 'giftCreditRedeemVisible', 'couponRule', 'paymentDialogPages', 'employeeSticker'];
                    $receiptKeys = ['showBarcodeOnBill', 'showBarcodeOnReturnSlip', 'receiptCodeType', 'showDiscountOnReceipt', 'discountDisplayMode', 'showTaxTableOnReceipt', 'receiptWidthInches', 'thankYouMessage', 'receiptFontFamily', 'receiptFormat', 'printMode', 'paymentQrMode', 'paymentUpiId', 'paymentQrImageUrl', 'paymentQrSize', 'posReceiptPrintCopies', 'generalFields', 'taxFields', 'productFields'];
                    $allowed = match ($request->input('settingsSection')) {
                        'sales' => $salesKeys,
                        'documents' => ['documentDesign'],
                        default => $receiptKeys,
                    };
                    $incoming = array_intersect_key($incoming, array_flip($allowed));
                    if (array_key_exists('cashOpeningCheck', $incoming) && ! in_array($incoming['cashOpeningCheck'], CashRegisterService::CASH_OPENING_MODES, true)) {
                        unset($incoming['cashOpeningCheck']);
                    }
                    // Employee sticker size: numbers inside the allowed ranges, or null for "same as product stickers".
                    if (array_key_exists('employeeSticker', $incoming)) {
                        $incoming['employeeSticker'] = EmployeeStickerSize::sanitize($incoming['employeeSticker']);
                    }
                    // The Document Invoices design, or null to go back to the standard layout.
                    if (array_key_exists('documentDesign', $incoming)) {
                        $incoming['documentDesign'] = DocumentDesign::sanitize($incoming['documentDesign']);
                    }
                    // The coupon rule: each number kept inside its range, anything missing back to its default.
                    if (array_key_exists('couponRule', $incoming)) {
                        $incoming['couponRule'] = GiftCreditService::normalizeCouponRule($incoming['couponRule']);
                    }
                    // The redeem box on the POS payment screen: a real yes or no. Anything else keeps what is saved.
                    if (array_key_exists('giftCreditRedeemVisible', $incoming)) {
                        $visible = filter_var($incoming['giftCreditRedeemVisible'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                        if ($visible === null) {
                            unset($incoming['giftCreditRedeemVisible']);
                        } else {
                            $incoming['giftCreditRedeemVisible'] = $visible;
                        }
                    }
                    // Days a credit note or gift voucher lasts (0 = never expires). Anything else keeps what is saved.
                    foreach (['creditNoteExpiryDays', 'voucherExpiryDays'] as $expiryKey) {
                        if (array_key_exists($expiryKey, $incoming)) {
                            $days = filter_var($incoming[$expiryKey], FILTER_VALIDATE_INT);
                            if ($days === false || $days < 0 || $days > 3650) {
                                unset($incoming[$expiryKey]);
                            } else {
                                $incoming[$expiryKey] = $days;
                            }
                        }
                    }
                    // Who may change the POS billing date is the tenant admin's call alone; anyone else keeps what is saved.
                    if (array_key_exists('billingDateChangers', $incoming)) {
                        if (! app(StoreContext::class)->isTenantAdmin($request->user())) {
                            unset($incoming['billingDateChangers']);
                        } else {
                            $changers = (array) $incoming['billingDateChangers'];
                            $incoming['billingDateChangers'] = [
                                'roles' => array_values(array_intersect((array) ($changers['roles'] ?? []), ['admin', 'manager', 'supervisor', 'accountant', 'cashier'])),
                                'users' => array_values(array_unique(array_map('intval', array_filter((array) ($changers['users'] ?? []), 'is_numeric')))),
                            ];
                        }
                    }
                    $incoming = array_replace($locked->receipt_customization ?? [], $incoming);
                }
                if (array_key_exists('paymentQrImageUrl', $incoming)) {
                    $image = trim((string) $incoming['paymentQrImageUrl']);
                    $incoming['paymentQrImageUrl'] = preg_match('~^data:image/(png|jpeg|jpg|webp);base64,[A-Za-z0-9+/=]+$~iD', $image) ? $image : '';
                }
                $locked->update(['receipt_customization' => $incoming]);

                return $incoming;
            });

            return response()->json([
                'success' => true,
                'message' => 'POS customization settings updated',
                'data' => $data,
            ]);
        }

        $store = $storeId ? app(StoreContext::class)->available($request->user())->find($storeId) : null;
        abort_if($storeId && ! $store, 404, 'Store not found');

        return response()->json([
            'success' => true,
            'data' => $store->receipt_customization ?? [],
        ]);
    }

    // Compatibility routes delegate to the same governance and validation service as company themes.
    public function getTheme(Request $request, $id)
    {
        return app(ThemeWorkspaceController::class)->index($request, $id);
    }

    public function updateTheme(Request $request, $id)
    {
        return app(ThemeWorkspaceController::class)->update($request, $id);
    }

    public function listThemePresets(Request $request, $id)
    {
        return app(ThemeWorkspaceController::class)->presets($request, $id);
    }

    public function saveThemePreset(Request $request, $id)
    {
        return app(ThemeWorkspaceController::class)->savePreset($request, $id);
    }

    public function applyThemePreset(Request $request, $id, $presetId)
    {
        return app(ThemeWorkspaceController::class)->applyPreset($request, $id, $presetId);
    }

    public function deleteThemePreset(Request $request, $id, $presetId)
    {
        return app(ThemeWorkspaceController::class)->deletePreset($request, $id, $presetId);
    }

    public function notify(Request $request)
    {
        return response()->json([
            'success' => true,
            'message' => 'System broadcast notification dispatched',
        ]);
    }
}
