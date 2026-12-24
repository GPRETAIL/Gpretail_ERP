<?php

namespace App\Services\Backup;

use App\Models\Backup;
use App\Services\Tenancy\StoreQuery;
use App\Services\Tenancy\StoreSchema;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

class BackupService
{
    /** Settings that hold keys and passwords (as a group or a single key). They never go into a backup file or come from one. */
    private const SECRET_CONFIGURATIONS = ['messaging', 'invoice_ai', 'gemini_api_key', 'space_ocr_api_key', 'openai_api_key', 'ocr_space_api_key'];

    /**
     * Module slug => [table => scope spec].
     * Scope types: none, self_id, store_id, store_id_or_company_id,
     * source_or_target_store_id, via_parent.
     */
    private const MODULE_MAP = [
        'sales' => [
            'pos_sales' => ['scope' => 'store_id'],
            'pos_sale_items' => ['scope' => 'via_parent', 'parent' => 'pos_sales', 'local_fk' => 'pos_sale_id'],
            'pos_payments' => ['scope' => 'via_parent', 'parent' => 'pos_sales', 'local_fk' => 'pos_sale_id'],
            'pos_returns' => ['scope' => 'store_id'],
            'pos_return_items' => ['scope' => 'via_parent', 'parent' => 'pos_returns', 'local_fk' => 'pos_return_id'],
            'gift_credits' => ['scope' => 'store_id'],
            'gift_credit_redemptions' => ['scope' => 'store_id'],
            'dealer_invoices' => ['scope' => 'store_id'],
            'dealer_invoice_items' => ['scope' => 'via_parent', 'parent' => 'dealer_invoices', 'local_fk' => 'dealer_invoice_id'],
            'sales_approvals' => ['scope' => 'store_id'],
            'sales_approval_items' => ['scope' => 'via_parent', 'parent' => 'sales_approvals', 'local_fk' => 'sales_approval_id'],
            'settlements' => ['scope' => 'store_id'],
            'cash_register_sessions' => ['scope' => 'store_id'],
        ],
        'warehouse' => [
            'stocks' => ['scope' => 'store_id'],
            'stock_transactions' => ['scope' => 'store_id'],
            'barcodes' => ['scope' => 'none'],
            'inventory_entries' => ['scope' => 'store_id'],
            'inventory_entry_items' => ['scope' => 'via_parent', 'parent' => 'inventory_entries', 'local_fk' => 'inventory_entry_id'],
            'direct_purchases' => ['scope' => 'store_id_or_company_id'],
            'direct_purchase_items' => ['scope' => 'via_parent', 'parent' => 'direct_purchases', 'local_fk' => 'direct_purchase_id'],
            'physical_stocks' => ['scope' => 'store_id'],
            'physical_stock_items' => ['scope' => 'via_parent', 'parent' => 'physical_stocks', 'local_fk' => 'physical_stock_id'],
            'physical_stock_counts' => ['scope' => 'via_parent', 'parent' => 'physical_stocks', 'local_fk' => 'physical_stock_id'],
            'stock_outwards' => ['scope' => 'source_or_target_store_id'],
            'stock_outward_items' => ['scope' => 'via_parent', 'parent' => 'stock_outwards', 'local_fk' => 'stock_outward_id'],
            'stock_batches' => ['scope' => 'store_id'],
            'stock_batch_allocations' => ['scope' => 'via_parent', 'parent' => 'stock_batches', 'local_fk' => 'stock_batch_id'],
            'purchase_invoices' => ['scope' => 'store_id'],
            'purchase_invoice_items' => ['scope' => 'via_parent', 'parent' => 'purchase_invoices', 'local_fk' => 'purchase_invoice_id'],
            'grns' => ['scope' => 'store_id'],
            'grn_items' => ['scope' => 'via_parent', 'parent' => 'grns', 'local_fk' => 'grn_id'],
            'purchase_returns' => ['scope' => 'store_id'],
            'purchase_return_items' => ['scope' => 'via_parent', 'parent' => 'purchase_returns', 'local_fk' => 'purchase_return_id'],
            'transport_entries' => ['scope' => 'none'],
            'transport_issues' => ['scope' => 'none'],
            'transport_receipts' => ['scope' => 'none'],
        ],
        'masters' => [
            'brands' => ['scope' => 'store_id_or_company_id'],
            'categories' => ['scope' => 'store_id_or_company_id'],
            'attribute_types' => ['scope' => 'store_id_or_company_id'],
            'attribute_values' => ['scope' => 'store_id_or_company_id'],
            'size_groups' => ['scope' => 'store_id_or_company_id'],
            'sizes' => ['scope' => 'store_id_or_company_id'],
            'taxes' => ['scope' => 'store_id_or_company_id'],
            'tax_slabs' => ['scope' => 'via_parent', 'parent' => 'taxes', 'local_fk' => 'tax_id'],
            'suppliers' => ['scope' => 'store_id_or_company_id'],
            'agents' => ['scope' => 'store_id_or_company_id'],
            'transports' => ['scope' => 'store_id_or_company_id'],
            'products' => ['scope' => 'store_id_or_company_id'],
            'product_variants' => ['scope' => 'via_parent', 'parent' => 'products', 'local_fk' => 'product_id'],
        ],
        'store' => [
            'stores' => ['scope' => 'self_id'],
            'dashboard_metric_snapshots' => ['scope' => 'store_id'],
            'roles' => ['scope' => 'none'],
            'permissions' => ['scope' => 'none'],
            'role_permissions' => ['scope' => 'none'],
            'printer_configs' => ['scope' => 'store_id'],
            // Login accounts - carries password hashes, so BackupController::store()
            // requires encryption whenever this table is part of the export.
            'users' => ['scope' => 'store_id', 'sensitive' => true],
            'user_table_preferences' => ['scope' => 'via_parent', 'parent' => 'users', 'local_fk' => 'user_id'],
        ],
        'crm' => [
            'customers' => ['scope' => 'store_id_or_company_id'],
            'customer_orders' => ['scope' => 'store_id'],
            'customer_order_items' => ['scope' => 'via_parent', 'parent' => 'customer_orders', 'local_fk' => 'customer_order_id'],
            'customer_order_communications' => ['scope' => 'via_parent', 'parent' => 'customer_orders', 'local_fk' => 'customer_order_id'],
            'loyalty_transactions' => ['scope' => 'via_parent', 'parent' => 'customers', 'local_fk' => 'customer_id'],
            'credit_ledgers' => ['scope' => 'via_parent', 'parent' => 'customers', 'local_fk' => 'customer_id'],
            'customer_prices' => ['scope' => 'store_id'],
        ],
        'finance' => [
            'supplier_payments' => ['scope' => 'store_id'],
            'supplier_payment_items' => ['scope' => 'via_parent', 'parent' => 'supplier_payments', 'local_fk' => 'supplier_payment_id'],
            'general_ledgers' => ['scope' => 'store_id'],
            // Double-entry books: ledgers before the vouchers and lines that reference them.
            'ledger_accounts' => ['scope' => 'store_id'],
            'vouchers' => ['scope' => 'store_id'],
            'voucher_lines' => ['scope' => 'store_id'],
        ],
        'settings' => [
            'system_configurations' => ['scope' => 'store_id_or_company_id'],
            'hr_departments' => ['scope' => 'store_id_or_company_id'],
            'hr_designations' => ['scope' => 'store_id_or_company_id'],
            'employees' => ['scope' => 'store_id'],
            'attendances' => ['scope' => 'via_parent', 'parent' => 'employees', 'local_fk' => 'employee_id'],
            'app_notifications' => ['scope' => 'store_id'],
        ],
        // HRMS. Departments, designations, employees and attendance are also listed under Settings
        // (where older backups and the failover catch-up sync have always had them).
        'hrms' => [
            'hr_departments' => ['scope' => 'store_id_or_company_id'],
            'hr_designations' => ['scope' => 'store_id_or_company_id'],
            'hr_leave_types' => ['scope' => 'store_id'],
            'hr_leave_policies' => ['scope' => 'store_id'],
            'hr_leave_policy_items' => ['scope' => 'via_parent', 'parent' => 'hr_leave_policies', 'local_fk' => 'policy_id'],
            'hr_salary_components' => ['scope' => 'store_id'],
            'hr_salary_structure_lines' => ['scope' => 'store_id'],
            'hr_payroll_settings' => ['scope' => 'store_id'],
            'hr_holidays' => ['scope' => 'store_id'],
            'employees' => ['scope' => 'store_id'],
            'attendances' => ['scope' => 'via_parent', 'parent' => 'employees', 'local_fk' => 'employee_id'],
            'hr_checkins' => ['scope' => 'store_id'],
            'hr_announcements' => ['scope' => 'store_id'],
            'hr_announcement_reads' => ['scope' => 'store_id'],
            'hr_tickets' => ['scope' => 'store_id'],
            'hr_ticket_replies' => ['scope' => 'store_id'],
            'hr_documents' => ['scope' => 'store_id'],
            'hr_shift_roster' => ['scope' => 'store_id'],
            'hr_requests' => ['scope' => 'store_id'],
            'hr_employee_movements' => ['scope' => 'store_id'],
            'hr_leave_applications' => ['scope' => 'store_id'],
            'hr_leave_ledger' => ['scope' => 'store_id'],
            'hr_payroll_runs' => ['scope' => 'store_id'],
            'hr_payslips' => ['scope' => 'store_id'],
            'hr_additional_pay' => ['scope' => 'store_id'],
            'hr_separations' => ['scope' => 'store_id'],
            'hr_settlements' => ['scope' => 'store_id'],
            'hr_loans' => ['scope' => 'store_id'],
            'hr_loan_recoveries' => ['scope' => 'store_id'],
            'hr_expense_claims' => ['scope' => 'store_id'],
            'hr_leave_encashments' => ['scope' => 'store_id'],
            'hr_tax_declarations' => ['scope' => 'store_id'],
            'hr_tax_declaration_items' => ['scope' => 'store_id'],
            'hr_tds_challans' => ['scope' => 'store_id'],
        ],
        'dashboard' => [],
        'analytical' => [],
    ];

    public function moduleOptions(): array
    {
        return array_keys(self::MODULE_MAP);
    }

    /**
     * @return array<string, array> table => scope spec
     */
    public function buildTableManifestForModules(array $moduleNames): array
    {
        $manifest = [];
        foreach ($moduleNames as $module) {
            foreach (self::MODULE_MAP[$module] ?? [] as $table => $spec) {
                $manifest[$table] = $spec;
            }
        }

        return $manifest;
    }

    public function fullTableManifest(): array
    {
        return $this->buildTableManifestForModules(array_keys(self::MODULE_MAP));
    }

    /**
     * What the local-server failover catch-up copies: every module except HRMS (its departments,
     * designations, employees and attendance still come through Settings). The HR records point at
     * login accounts the catch-up does not copy, so applying them on a local server could fail.
     */
    public function catchUpTableManifest(): array
    {
        return $this->buildTableManifestForModules(array_values(array_diff(array_keys(self::MODULE_MAP), ['hrms'])));
    }

    /**
     * True if the manifest includes a table marked 'sensitive' (e.g. users - password hashes).
     */
    public function manifestContainsSensitiveTable(array $manifest): bool
    {
        foreach ($manifest as $spec) {
            if (! empty($spec['sensitive'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove sensitive tables from a manifest - used for unattended scheduled backups,
     * which always run without encryption (no human present to supply a password).
     */
    public function stripSensitiveTables(array $manifest): array
    {
        return array_filter($manifest, fn ($spec) => empty($spec['sensitive']));
    }

    /**
     * @return array<string, array> table => rows[]
     */
    public function exportTablesToJson(array $manifest, ?int $companyId, ?Carbon $since): array
    {
        $connection = DB::connection();
        $wasLogging = $connection->logging();
        $connection->disableQueryLog();
        try {
            $exported = [];

            foreach ($manifest as $table => $spec) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                $query = DB::table($table);
                if ($companyId) {
                    $this->scopeBackupOwnership($query, $table, $table, $companyId);
                }
                $this->applyScope($query, $table, $spec, $companyId, $manifest);

                if ($table === 'system_configurations') {
                    $internalKeys = self::SECRET_CONFIGURATIONS;
                    foreach (['group', 'group_name', 'key', 'config_key'] as $column) {
                        if (Schema::hasColumn($table, $column)) {
                            $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, $internalKeys));
                        }
                    }
                }

                if ($since && Schema::hasColumn($table, 'updated_at')) {
                    $query->where('updated_at', '>', $since);
                }

                $tableRows = [];
                foreach ($query->cursor() as $row) {
                    $arr = (array) $row;
                    if ($table === 'employees') {
                        // The staff-app PIN hash: a 4-6 digit PIN is quick to guess from its hash, so it
                        // never leaves the server. Restored employees get a new PIN from HR.
                        unset($arr['app_pin']);
                    }
                    if ($table === 'stores') {
                        unset(
                            $arr['platform_licence_token'],
                            $arr['admin_password'],
                            $arr['einvoice_password'],
                            $arr['gst_access_key'],
                            $arr['backup_settings']
                        );
                    }

                    $tableRows[] = $arr;
                }
                $exported[$table] = $tableRows;
            }

            return $exported;
        } finally {
            if ($wasLogging) {
                $connection->enableQueryLog();
            }
        }
    }

    private function applyScope($query, string $table, array $spec, ?int $companyId, array $manifest): void
    {
        if (! $companyId) {
            return;
        }

        switch ($spec['scope']) {
            case 'self_id':
                $query->where('id', $companyId);
                break;
            case 'store_id':
                $query->where('store_id', $companyId);
                break;
            case 'store_id_or_company_id':
                $columns = array_values(array_intersect(['store_id', 'company_id'], Schema::getColumnListing($table)));
                if (! $columns) {
                    throw new RuntimeException('No supported store ownership on backup table: '.$table);
                }
                StoreQuery::ownership($query, $table, $columns, [$companyId]);
                break;
            case 'source_or_target_store_id':
                $query->where(fn ($q) => $q->where('source_store_id', $companyId)->orWhere('target_store_id', $companyId));
                break;
            case 'via_parent':
                $parentTable = $spec['parent'];
                $parentSpec = self::findSpecForTable($parentTable) ?? ['scope' => 'store_id'];
                $query->whereIn($spec['local_fk'], function ($sub) use ($parentTable, $parentSpec, $companyId) {
                    $sub->select('id')->from($parentTable);
                    $this->applyScope($sub, $parentTable, $parentSpec, $companyId, []);
                });
                break;
            case 'none':
            default:
                break;
        }
    }

    private static function findSpecForTable(string $table): ?array
    {
        foreach (self::MODULE_MAP as $tables) {
            if (isset($tables[$table])) {
                return $tables[$table];
            }
        }

        return null;
    }

    public function writeBackupArchive(array $exportedData, array $manifest, string $baseName): string
    {
        $dir = storage_path('app/private/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        chmod($dir, 0700);

        $zipPath = $dir.DIRECTORY_SEPARATOR.$baseName.'.zip';
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not create backup archive at {$zipPath}");
        }

        $tableMeta = [];
        foreach ($exportedData as $table => $rows) {
            $zip->addFromString("tables/{$table}.json", json_encode($rows, JSON_UNESCAPED_UNICODE));
            $tableMeta[$table] = [
                'row_count' => count($rows),
                'scope' => $manifest[$table]['scope'] ?? 'none',
            ];
        }

        $manifestJson = [
            'app' => 'Vynerix ERP',
            'generated_at' => now()->toIso8601String(),
            'tables' => $tableMeta,
        ];
        $zip->addFromString('manifest.json', json_encode($manifestJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $zip->close();
        @chmod($zipPath, 0600);

        return $zipPath;
    }

    private const ENC_MAGIC_V2 = 'VXENC2';

    public function encryptArchive(string $zipPath, string $password): string
    {
        $data = file_get_contents($zipPath);
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $key = hash_pbkdf2('sha256', $password, $salt, 100000, 32, true);
        $tag = '';
        $cipher = openssl_encrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        if ($cipher === false) {
            throw new RuntimeException('Failed to encrypt backup archive.');
        }

        $encPath = $zipPath.'.enc';
        $encrypted = self::ENC_MAGIC_V2.$salt.$iv.$tag.$cipher;
        if (file_put_contents($encPath, $encrypted) !== strlen($encrypted)) {
            throw new RuntimeException('Failed to persist encrypted backup archive. The original archive was retained.');
        }
        @chmod($encPath, 0600);
        @unlink($zipPath);

        return $encPath;
    }

    public function decryptArchive(string $encPath, string $password): string
    {
        $blob = (string) file_get_contents($encPath);
        if (str_starts_with($blob, self::ENC_MAGIC_V2)) {
            $offset = strlen(self::ENC_MAGIC_V2);
            $salt = substr($blob, $offset, 16);
            $iv = substr($blob, $offset + 16, 12);
            $tag = substr($blob, $offset + 28, 16);
            $cipher = substr($blob, $offset + 44);
            $key = hash_pbkdf2('sha256', $password, $salt, 100000, 32, true);
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        } else {
            // Backward compatibility for legacy AES-256-CBC archives
            $iv = substr($blob, 0, 16);
            $cipher = substr($blob, 16);
            $key = hash('sha256', $password, true);
            $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        }

        if ($plain === false) {
            throw new RuntimeException('Incorrect password or corrupted backup file.');
        }

        $tmpDir = storage_path('app/private/backups/tmp');
        if (! is_dir($tmpDir)) {
            mkdir($tmpDir, 0700, true);
        }
        chmod($tmpDir, 0700);
        $tmpZip = $tmpDir.DIRECTORY_SEPARATOR.'decrypt_'.uniqid().'.zip';
        file_put_contents($tmpZip, $plain);
        chmod($tmpZip, 0600);

        $zip = new ZipArchive;
        if ($zip->open($tmpZip) !== true) {
            @unlink($tmpZip);
            throw new RuntimeException('Incorrect password or corrupted backup file.');
        }
        $zip->close();

        return $tmpZip;
    }

    /**
     * @return array{restoredRows: int, tables: array<string,int>}
     */
    /**
     * Restore straight from the zip archive's in-memory entries - no extract-to-disk
     * step. Avoids writing/reading N small files per table, which dominated the time
     * for large restores (measured: extracting to disk first made this meaningfully
     * slower than reading each table's JSON directly out of the zip stream).
     */
    public function restoreTablesFromArchive(string $zipPath, ?array $tableFilter, ?int $targetCompanyId, ?int $originalCompanyId): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Could not open backup archive.');
        }

        $manifestRaw = $zip->getFromName('manifest.json');
        if ($manifestRaw === false) {
            $zip->close();

            throw new RuntimeException('Backup archive is missing manifest.json.');
        }
        $manifest = json_decode($manifestRaw, true) ?? [];
        $tables = array_keys($manifest['tables'] ?? []);

        if ($tableFilter) {
            $tables = array_values(array_intersect($tables, $tableFilter));
        }

        // Restore prerequisites before their dependants, even when an archive
        // lists sales/warehouse ahead of product/customer masters.
        $remaining = array_fill_keys(array_filter($tables, fn ($table) => Schema::hasTable($table)), true);
        $tables = [];
        while ($remaining) {
            $progress = false;
            foreach (array_keys($remaining) as $table) {
                if (! self::findSpecForTable($table)) {
                    $zip->close();
                    throw new RuntimeException('Unsupported table in tenant backup: '.$table);
                }
                $dependencies = array_column(app(StoreSchema::class)->foreignKeys($table), 'foreign_table');
                if (array_intersect(array_diff($dependencies, [$table]), array_keys($remaining))) {
                    continue;
                }
                $tables[] = $table;
                unset($remaining[$table]);
                $progress = true;
            }
            if (! $progress) {
                $zip->close();
                throw new RuntimeException('This backup has cyclic dependencies and requires a validated recovery migration.');
            }
        }

        $restoredRows = 0;
        $tableCounts = [];
        $skippedTables = [];

        try {
            DB::transaction(function () use ($zip, $tables, $targetCompanyId, $originalCompanyId, &$restoredRows, &$tableCounts, &$skippedTables) {
                foreach ($tables as $table) {
                    if (in_array($table, ['platform_activations', 'personal_access_tokens', 'store_local_nodes'], true)) {
                        continue;
                    }
                    if (! Schema::hasTable($table)) {
                        continue;
                    }
                    $raw = $zip->getFromName("tables/{$table}.json");
                    $rows = $raw === false ? [] : (json_decode($raw, true) ?? []);
                    if (! $rows) {
                        $tableCounts[$table] = 0;

                        continue;
                    }

                    // Never blindly rewrite the stores table itself when restoring into a
                    // different target - would clobber the target store's own profile.
                    if ($table === 'stores') {
                        $tableCounts[$table] = 0;

                        continue;
                    }
                    if (in_array($table, ['roles', 'permissions', 'role_permissions'], true)
                        && ! array_intersect(['store_id', 'company_id'], Schema::getColumnListing($table))) {
                        // These are installation-wide definitions, not tenant data.
                        $tableCounts[$table] = 0;
                        $skippedTables[] = $table;

                        continue;
                    }

                    if ($targetCompanyId && $originalCompanyId && $targetCompanyId !== $originalCompanyId) {
                        $rows = $this->rewriteScopeColumn($table, $rows, $originalCompanyId, $targetCompanyId);
                    }

                    $rows = $this->filterImportConfigurationRows($table, $rows);
                    if (! $rows) {
                        $tableCounts[$table] = 0;

                        continue;
                    }
                    if ($table === 'users') {
                        $superAdminIds = array_fill_keys(DB::table('users')->where('role', 'super_admin')->pluck('id')->all(), true);
                        foreach ($rows as $row) {
                            if (($row['role'] ?? '') === 'super_admin'
                                || (isset($row['id']) && isset($superAdminIds[$row['id']]))) {
                                throw new RuntimeException('Platform administrators cannot be restored through tenant backups.');
                            }
                        }
                    }

                    if ($targetCompanyId) {
                        $this->assertRestoreScope($table, $rows, $targetCompanyId);
                    }

                    $uniqueBy = $table === 'role_permissions' ? ['role_id', 'permission_id'] : ['id'];
                    $updateColumns = array_values(array_diff(array_keys($rows[0]), $uniqueBy));

                    $this->upsertRows($table, $rows, $uniqueBy, $updateColumns);

                    $tableCounts[$table] = count($rows);
                    $restoredRows += count($rows);
                }
            });

        } finally {
            $zip->close();
        }

        return ['restoredRows' => $restoredRows, 'tables' => $tableCounts, 'skippedTables' => $skippedTables];
    }

    private function assertRestoreScope(string $table, array $rows, int $storeId): void
    {
        $grammar = DB::connection()->getQueryGrammar();
        $ownership = array_intersect(['store_id', 'company_id'], Schema::getColumnListing($table));
        $spec = self::findSpecForTable($table);
        if ($ownership && ($spec['scope'] ?? '') !== 'via_parent') {
            // Direct ownership has the same consistency rule as StoreQuery::ownership:
            // at least one owner, and every non-null owner must match the target.
            $assertOwner = function (array $row, string $message) use ($ownership, $storeId): void {
                $hasOwner = false;
                foreach ($ownership as $column) {
                    if (($row[$column] ?? null) === null) {
                        continue;
                    }
                    if (filter_var($row[$column], FILTER_VALIDATE_INT) !== $storeId) {
                        throw new RuntimeException($message);
                    }
                    $hasOwner = true;
                }
                if (! $hasOwner) {
                    throw new RuntimeException($message);
                }
            };
            foreach ($rows as $row) {
                $assertOwner($row, 'Archive contains records outside the selected store or an unsupported ownership relationship.');
            }
            $ids = array_values(array_unique(array_column($rows, 'id')));
            foreach (array_chunk($ids, 500) as $idChunk) {
                $existingById = DB::table($table)->whereIn('id', $idChunk)->get(array_merge(['id'], $ownership))->keyBy('id');
                foreach ($existingById as $row) {
                    $assertOwner((array) $row, 'Archive record IDs conflict with another store.');
                }
            }

            return;
        }

        // Indirectly owned children still require the registered parent relationship;
        // a matching or missing child store_id alone cannot prove ownership.
        foreach (array_chunk($rows, 20) as $batch) {
            $batch = array_map(fn ($row) => $row + array_fill_keys($ownership, null), $batch);
            $incoming = null;
            $columns = array_keys($batch[0]);
            foreach ($batch as $row) {
                if (array_diff($columns, array_keys($row)) || array_diff(array_keys($row), $columns)) {
                    throw new RuntimeException('Archive records have inconsistent columns.');
                }
                $select = DB::query()->selectRaw(implode(', ', array_map(fn ($column) => '? as '.$grammar->wrap($column), $columns)), array_map(fn ($column) => $row[$column], $columns));
                if ($incoming === null) {
                    $incoming = $select;
                } else {
                    $incoming->unionAll($select);
                }
            }
            $scope = DB::query()->fromSub($incoming, 'restore_candidate');
            if (! $this->scopeBackupOwnership($scope, $table, 'restore_candidate', $storeId) || $scope->count() !== count($batch)) {
                throw new RuntimeException('Archive contains records outside the selected store or an unsupported ownership relationship.');
            }
        }
        $owned = DB::table($table)->select($table.'.id');
        if (! $this->scopeBackupOwnership($owned, $table, $table, $storeId)) {
            throw new RuntimeException('Archive contains records outside the selected store or an unsupported ownership relationship.');
        }
        foreach (array_chunk(array_values(array_unique(array_column($rows, 'id'))), 500) as $idChunk) {
            if (DB::table($table)->whereIn('id', $idChunk)->whereNotIn('id', clone $owned)->exists()) {
                throw new RuntimeException('Archive record IDs conflict with another store.');
            }
        }
    }

    private function scopeBackupOwnership($query, string $table, string $alias, int $storeId): bool
    {
        $spec = self::findSpecForTable($table);
        if (($spec['scope'] ?? '') !== 'via_parent') {
            return StoreQuery::scope($query, $table, $alias, [$storeId]);
        }
        // Legacy child rows may have NULL in a newly added ownership column.
        // Their registered parent still proves ownership; a conflicting explicit
        // ownership value must never be treated as belonging to that parent.
        foreach (array_intersect(['store_id', 'company_id'], Schema::getColumnListing($table)) as $column) {
            $query->where(fn ($q) => $q->whereNull($alias.'.'.$column)->orWhere($alias.'.'.$column, $storeId));
        }
        $this->applyScope($query, $table, $spec, $storeId, []);

        return true;
    }

    /**
     * Merge-safe counterpart to restoreTablesFromArchive(), for local-server /
     * cloud-failover catch-up sync rather than a Backup Center restore. The
     * difference matters because the target here is a *live, concurrently
     * written* database, not an isolated restore target:
     *  - Never remaps store/company scope columns (source and target are always
     *    the same store for catch-up -- there is no "restore into a different
     *    store" concept here).
     *  - Does touch the stores table (a catch-up genuinely wants this store's
     *    latest profile row, unlike a cross-store restore where overwriting the
     *    target's own identity would be wrong).
     *  - Skips any incoming row that is not newer (by updated_at) than what's
     *    already there, so a stale cloud snapshot can never regress a row this
     *    install has updated more recently on its own. Tables with no
     *    updated_at column (pivot-style, e.g. role_permissions) are upserted
     *    unconditionally, since there's nothing to compare and duplicate
     *    application is harmless for them.
     *
     * @param  array<string, array>  $exportedData  table => rows[], as produced by exportTablesToJson()
     * @return array{mergedRows: int, tables: array<string,int>}
     */
    public function mergeTablesFromExport(array $exportedData): array
    {
        $mergedRows = 0;
        $tableCounts = [];

        DB::transaction(function () use ($exportedData, &$mergedRows, &$tableCounts) {
            foreach ($exportedData as $table => $rows) {
                if (in_array($table, ['users', 'auth_sessions', 'audit_logs', 'sync_checkpoints', 'platform_activations', 'personal_access_tokens', 'store_local_nodes'], true)) {
                    continue;
                }
                $rows = $this->filterImportConfigurationRows($table, $rows);
                if ($table === 'stores') {
                    foreach ($rows as &$storeRow) {
                        foreach (['admin_password', 'einvoice_password', 'gst_access_key', 'backup_settings', 'platform_store_id', 'platform_company_code', 'platform_active_till', 'platform_subscription', 'platform_licence_token', 'activation_required', 'activated_at', 'is_active', 'code'] as $field) {
                            unset($storeRow[$field]);
                        }
                    }
                    unset($storeRow);
                }
                if (! Schema::hasTable($table) || ! $rows) {
                    $tableCounts[$table] = 0;

                    continue;
                }

                $uniqueBy = $table === 'role_permissions' ? ['role_id', 'permission_id'] : ['id'];
                $toApply = Schema::hasColumn($table, 'updated_at')
                    ? $this->filterNewerRows($table, $rows, $uniqueBy)
                    : $rows;

                if ($toApply && $table === 'stores') {
                    // A store's identity fields (code, licence, activation) are stripped above, so a store row can
                    // only update the store that is already here. Inserting it would lack its required code, and
                    // the database refused the whole copy as soon as the store had changed on the other side.
                    foreach ($toApply as $storeRow) {
                        DB::table('stores')->where('id', $storeRow['id'] ?? 0)->update(Arr::except($storeRow, ['id']));
                    }
                } elseif ($toApply) {
                    $updateColumns = array_values(array_diff(array_keys($toApply[0]), $uniqueBy));
                    $this->upsertRows($table, $toApply, $uniqueBy, $updateColumns);
                }

                $tableCounts[$table] = count($toApply);
                $mergedRows += count($toApply);
            }
        });

        return ['mergedRows' => $mergedRows, 'tables' => $tableCounts];
    }

    private function upsertRows(string $table, array $rows, array $uniqueBy, array $updateColumns): void
    {
        // Key lookups are not the only source of placeholders: each row contributes
        // one binding per column. Keep wide imports within SQLite/MySQL limits too.
        $bindingBudget = DB::connection()->getDriverName() === 'sqlite' ? 900 : 60000;
        $batchSize = min(1000, max(1, intdiv($bindingBudget, max(1, count($rows[0])))));
        foreach (array_chunk($rows, $batchSize) as $chunk) {
            DB::table($table)->upsert($chunk, $uniqueBy, $updateColumns);
        }
    }

    private function filterImportConfigurationRows(string $table, array $rows): array
    {
        if ($table !== 'system_configurations') {
            return $rows;
        }
        $internalKeys = self::SECRET_CONFIGURATIONS;
        $columns = array_intersect(['group', 'group_name', 'key', 'config_key'], Schema::getColumnListing($table));
        $protectedIds = DB::table($table)->where(function ($query) use ($columns, $internalKeys) {
            foreach ($columns as $column) {
                $query->orWhereIn($column, $internalKeys);
            }
        })->pluck('id')->all();

        return array_values(array_filter($rows, function ($row) use ($columns, $internalKeys, $protectedIds) {
            if (in_array((int) ($row['id'] ?? 0), $protectedIds, true)) {
                return false;
            }
            foreach ($columns as $column) {
                if (in_array(strtolower((string) ($row[$column] ?? '')), $internalKeys, true)) {
                    return false;
                }
            }

            return true;
        }));
    }

    private function filterNewerRows(string $table, array $rows, array $uniqueBy): array
    {
        $keyOf = fn (array $row) => implode('|', array_map(fn ($k) => $row[$k] ?? '', $uniqueBy));

        $allKeys = array_values(array_unique(array_filter(array_column($rows, $uniqueBy[0]), fn ($v) => $v !== null)));
        $existing = collect();
        foreach (array_chunk($allKeys, 500) as $keyChunk) {
            $chunkRows = DB::table($table)
                ->whereIn($uniqueBy[0], $keyChunk)
                ->get(array_merge($uniqueBy, ['updated_at']));
            foreach ($chunkRows as $r) {
                $existing->put(implode('|', array_map(fn ($k) => $r->$k, $uniqueBy)), $r);
            }
        }

        return array_values(array_filter($rows, function ($row) use ($existing, $keyOf) {
            $existingRow = $existing->get($keyOf($row));

            if (! $existingRow) {
                return true;
            }

            if (empty($row['updated_at'])) {
                return false;
            }

            return Carbon::parse($row['updated_at'])->gt(Carbon::parse($existingRow->updated_at));
        }));
    }

    private function rewriteScopeColumn(string $table, array $rows, int $originalCompanyId, int $targetCompanyId): array
    {
        $spec = self::findSpecForTable($table);
        if (! $spec) {
            return $rows;
        }

        return array_map(function ($row) use ($spec, $originalCompanyId, $targetCompanyId) {
            switch ($spec['scope']) {
                case 'store_id':
                    if (($row['store_id'] ?? null) == $originalCompanyId) {
                        $row['store_id'] = $targetCompanyId;
                    }
                    break;
                case 'store_id_or_company_id':
                    if (($row['store_id'] ?? null) == $originalCompanyId) {
                        $row['store_id'] = $targetCompanyId;
                    }
                    if (($row['company_id'] ?? null) == $originalCompanyId) {
                        $row['company_id'] = $targetCompanyId;
                    }
                    break;
                case 'source_or_target_store_id':
                    if (($row['source_store_id'] ?? null) == $originalCompanyId) {
                        $row['source_store_id'] = $targetCompanyId;
                    }
                    if (($row['target_store_id'] ?? null) == $originalCompanyId) {
                        $row['target_store_id'] = $targetCompanyId;
                    }
                    break;
            }

            return $row;
        }, $rows);
    }

    public function findLatestSuccessfulBackup(?int $companyId): ?Backup
    {
        return Backup::where('status', 'success')
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->when(! $companyId, fn ($q) => $q->whereNull('company_id'))
            ->orderByDesc('completed_at')
            ->first();
    }

    /**
     * The next time a store's scheduled backup is due. The time of day (and the weekday / day of month) is the shop's:
     * business time zone, so "02:00" is 2 am in India, not 2 am UTC (7:30 am). Returned in the app time zone (UTC).
     */
    public function computeNextScheduledAt(array $settings, ?Carbon $from = null): Carbon
    {
        $zone = config('app.business_timezone');
        $from = ($from ?: now())->copy()->setTimezone($zone);
        $time = $settings['schedule_time'] ?? '02:00';
        [$hour, $minute] = array_map('intval', explode(':', $time.':00'));

        $frequency = $settings['schedule_frequency'] ?? 'daily';
        $next = $from->copy()->setTime($hour, $minute, 0);

        if ($next->lte($from)) {
            $next->addDay();
        }

        if ($frequency === 'weekly') {
            $targetDow = (int) ($settings['schedule_day_of_week'] ?? 1);
            while ((int) $next->dayOfWeek !== $targetDow) {
                $next->addDay();
            }
        } elseif ($frequency === 'monthly') {
            $targetDom = min((int) ($settings['schedule_day_of_month'] ?? 1), 28);
            $next->day($targetDom);
            if ($next->lte($from)) {
                $next->addMonthNoOverflow()->day($targetDom);
            }
        }

        return $next->setTimezone(config('app.timezone'));
    }

    public function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $power = (int) floor(log($bytes, 1024));
        $power = min($power, count($units) - 1);

        return round($bytes / (1024 ** $power), 1).' '.$units[$power];
    }

    // ─── Oracle Cloud Infrastructure (OCI) Object Storage ─────────────────────

    /**
     * Check whether OCI Object Storage credentials are configured in backup_settings.
     * Free tier: 20 GB storage, 10 TB egress/month, 50 000 API calls/month.
     */
    public static function isCloudConfigured(array $settings): bool
    {
        return ! empty($settings['oci_namespace'])
            && ! empty($settings['oci_region'])
            && ! empty($settings['oci_access_key_id'])
            && ! empty($settings['oci_secret_access_key'])
            && ! empty($settings['oci_bucket']);
    }

    /**
     * Build an on-the-fly S3-compatible Flysystem disk from OCI Customer Secret Key credentials.
     * OCI S3-compatible endpoint: https://{namespace}.compat.objectstorage.{region}.oraclecloud.com
     * Does NOT modify the global filesystem config.
     */
    public function buildOciDisk(array $settings): Filesystem
    {
        $namespace = trim((string) ($settings['oci_namespace'] ?? ''));
        $region = trim((string) ($settings['oci_region'] ?? 'ap-mumbai-1'));
        if (! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9-]{0,62}\z/', $namespace)
            || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9-]{0,62}\z/', $region)) {
            throw new RuntimeException('Enter an OCI namespace and region, without a URL, port or path.');
        }
        $endpoint = "https://{$namespace}.compat.objectstorage.{$region}.oraclecloud.com";

        $config = [
            'driver' => 's3',
            'key' => $settings['oci_access_key_id'],
            'secret' => $settings['oci_secret_access_key'],
            'region' => $region,
            'bucket' => $settings['oci_bucket'],
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
            'version' => 'latest',
            'throw' => true,
        ];

        $config['http'] = ['verify' => true];

        return Storage::build($config);
    }

    /**
     * Upload a local backup file to OCI Object Storage.
     * Returns the remote object path stored in the bucket.
     */
    public function uploadToCloud(string $localPath, array $settings): string
    {
        $disk = $this->buildOciDisk($settings);
        $remotePath = 'backups/'.basename($localPath);
        $stream = fopen($localPath, 'rb');

        if ($stream === false) {
            throw new RuntimeException("Cannot open local backup file for cloud upload: {$localPath}");
        }

        try {
            $disk->writeStream($remotePath, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $remotePath;
    }

    /**
     * Download a backup from OCI Object Storage to a local temp file and return its path.
     */
    public function downloadFromCloud(string $remotePath, array $settings): string
    {
        $disk = $this->buildOciDisk($settings);
        $tmpDir = storage_path('app/private/backups/tmp');
        if (! is_dir($tmpDir)) {
            mkdir($tmpDir, 0700, true);
        }

        chmod($tmpDir, 0700);
        $tmpPath = $tmpDir.DIRECTORY_SEPARATOR.'cloud_dl_'.uniqid().'_'.basename($remotePath);
        $stream = $disk->readStream($remotePath);

        if (! is_resource($stream)) {
            throw new RuntimeException("Could not read backup from cloud storage: {$remotePath}");
        }

        try {
            file_put_contents($tmpPath, $stream);
            chmod($tmpPath, 0600);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $tmpPath;
    }

    /**
     * Delete a backup object from OCI Object Storage.
     */
    public function deleteFromCloud(string $remotePath, array $settings): void
    {
        $disk = $this->buildOciDisk($settings);
        $disk->delete($remotePath);
    }

    /**
     * Test the OCI Object Storage connection by listing the backups prefix.
     * Returns ['ok' => bool, 'message' => string].
     */
    public function testCloudConnection(array $settings): array
    {
        if (! self::isCloudConfigured($settings)) {
            return ['ok' => false, 'message' => 'OCI credentials are incomplete. Please fill in all fields.'];
        }

        try {
            $disk = $this->buildOciDisk($settings);
            $disk->files('backups');  // lists prefix — throws on auth/network failure

            return ['ok' => true, 'message' => 'Connection to OCI Object Storage successful.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Connection failed: '.$e->getMessage()];
        }
    }

    /**
     * Get the total storage bytes used in the OCI bucket by summing all backup object sizes.
     */
    public function cloudStorageUsedBytes(array $settings): int
    {
        if (! self::isCloudConfigured($settings)) {
            return 0;
        }

        try {
            $disk = $this->buildOciDisk($settings);
            $files = $disk->allFiles('backups');
            $total = 0;
            foreach ($files as $file) {
                $total += $disk->size($file);
            }

            return $total;
        } catch (\Throwable) {
            return 0;
        }
    }
}
