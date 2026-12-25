<?php

namespace App\Services\Masters;

use App\Http\Middleware\CaptureSyncOutbox;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a master record only when nothing uses it. The database removes bill lines, stock history and payments
 * together with the product, supplier, customer or login they point at, so a used record is switched off instead.
 *
 * USED_IN and GOES_WITH name every "table.column" that points at such a record. SafeDeleteTest fails when a new
 * table is in neither list.
 */
class SafeDelete
{
    /** The record is kept, switched off, when any of these has a row for it. */
    public const USED_IN = [
        'products' => [
            'pos_sale_items.product_id', 'pos_return_items.product_id', 'dealer_invoice_items.product_id', 'dealer_invoice_return_items.product_id',
            'delivery_items.product_id', 'sales_approval_items.product_id', 'customer_order_items.product_id', 'direct_purchase_items.product_id',
            'purchase_invoice_items.product_id', 'purchase_order_items.product_id', 'purchase_return_items.product_id', 'grn_items.product_id',
            'inventory_entries.product_id', 'inventory_entry_items.product_id', 'physical_stock_items.product_id', 'stock_outward_items.product_id',
            'stock_outward_items.received_product_id', 'stock_transactions.product_id', 'products.parent_product_id',
        ],
        'suppliers' => [
            'direct_purchases.supplier_id', 'purchase_invoices.supplier_id', 'purchase_orders.supplier_id', 'purchase_returns.supplier_id',
            'supplier_payments.supplier_id', 'grns.supplier_id', 'inventory_entries.supplier_id', 'customer_orders.supplier_id',
        ],
        'customers' => [
            'pos_sales.customer_id', 'pos_returns.customer_id', 'dealer_invoices.customer_id', 'dealer_invoice_returns.customer_id',
            'dealer_receipts.customer_id', 'credit_ledgers.customer_id', 'customer_orders.customer_id', 'deliveries.customer_id',
            'gift_credits.customer_id', 'loyalty_transactions.customer_id', 'sales_approvals.customer_id',
        ],
        'employees' => [
            'attendances.employee_id', 'hr_additional_pay.employee_id', 'hr_checkins.employee_id', 'hr_documents.employee_id',
            'hr_employee_movements.employee_id', 'hr_employee_movements.new_employee_id', 'hr_expense_claims.employee_id',
            'hr_leave_applications.employee_id', 'hr_leave_encashments.employee_id', 'hr_loans.employee_id', 'hr_payslips.employee_id',
            'hr_requests.employee_id', 'hr_separations.employee_id', 'hr_settlements.employee_id', 'hr_tax_declarations.employee_id',
            'hr_tickets.employee_id', 'incentive_payouts.employee_id', 'customer_orders.salesman_id', 'pos_sale_items.sales_man_id', 'sales_approval_items.sales_man_id',
            'transport_issues.collected_by_id', 'transport_receipts.received_by_id',
            'cash_register_sessions.cashier_employee_id', 'cash_register_sessions.received_by_employee_id', 'cash_register_sessions.paid_by_employee_id',
        ],
        // The first two would be removed with the login; the others would lose the name of who made them.
        'users' => [
            'pos_sales.user_id', 'cash_register_sessions.user_id', 'pos_returns.created_by', 'dealer_invoices.created_by', 'dealer_invoices.cancelled_by',
            'dealer_invoice_returns.created_by', 'dealer_receipts.created_by', 'dealer_receipts.cancelled_by', 'credit_ledgers.created_by',
            'gift_credits.created_by', 'gift_credits.cancelled_by', 'customer_orders.created_by', 'sales_approvals.created_by', 'sales_approvals.decided_by',
            'approval_requests.requested_by', 'approval_requests.decided_by', 'settlements.settled_by', 'direct_purchases.created_by',
            'purchase_invoices.created_by', 'purchase_orders.created_by', 'purchase_orders.approved_by', 'purchase_returns.created_by',
            'supplier_payments.created_by', 'inventory_entries.created_by', 'stock_outwards.created_by', 'stock_outwards.received_by',
            'stock_transactions.created_by', 'physical_stocks.created_by', 'physical_stocks.approved_by', 'vouchers.created_by',
            'hr_payroll_runs.created_by', 'hr_payroll_runs.submitted_by', 'hr_settlements.submitted_by', 'hr_loans.decided_by',
            'hr_leave_applications.decided_by', 'hr_expense_claims.decided_by', 'setting_changes.user_id', 'audit_logs.user_id',
        ],
        'transports' => ['transport_entries.transport_id', 'purchase_returns.transport_id', 'direct_purchases.transport_id', 'purchase_invoices.transport_id'],
        // Products and purchases without their tax would be billed or reported at 0%.
        'taxes' => ['products.tax_id', 'products.purchase_tax_id', 'products.sales_tax_id', 'direct_purchase_items.tax_id',
            'purchase_invoice_items.tax_id', 'inventory_entries.tax_id', 'agents.tax_id', 'purchase_returns.tax_id'],
        // Without these the records below would lose the value, and nobody would be told.
        'brands' => ['products.brand_id', 'product_variants.brand_id', 'direct_purchase_items.brand_id', 'inventory_entries.brand_id', 'customer_order_items.brand_id'],
        'categories' => ['products.category_id', 'categories.parent_id'],
        'sizes' => ['product_variants.size_id', 'customer_order_items.size_id'],
        'size_groups' => ['sizes.size_group_id', 'products.size_group_id'],
        'attribute_values' => ['product_variants.color_id', 'direct_purchase_items.color_id', 'inventory_entries.color_id', 'customer_order_items.colour_id'],
        'agents' => ['purchase_returns.agent_id'],
        'hr_departments' => ['employees.department_id', 'hr_designations.department_id', 'hr_announcements.department_id', 'incentive_targets.department_id', 'hr_shift_roster.working_hour_id'],
        'hr_designations' => ['employees.designation_id'],
        'system_configurations' => [
            'agents.agent_type_id', 'agents.bank_id', 'agents.city_id', 'agents.state_id', 'customers.customer_category_id', 'customers.state_id',
            'customer_orders.city_id', 'customer_orders.counter_id', 'customer_orders.location_id', 'cash_register_sessions.counter_id',
            'cash_register_sessions.location_id', 'counter_billing_dates.counter_id', 'gift_credits.counter_id', 'pos_returns.counter_id',
            'pos_sales.counter_id', 'pos_sales.place_of_supply_state_id', 'sales_approvals.place_of_supply_state_id', 'settlements.counter_id', 'users.counter_id',
        ],
        // A store is never switched off here: StoreController refuses the delete.
        'stores' => ['products.company_id', 'customers.store_id', 'suppliers.store_id', 'employees.store_id', 'pos_sales.store_id', 'dealer_invoices.store_id',
            'direct_purchases.store_id', 'purchase_invoices.store_id', 'inventory_entries.store_id', 'stock_transactions.store_id',
            'vouchers.store_id', 'system_configurations.store_id', 'warehouses.store_id'],
    ];

    /** Only describes the record, so it is removed with it. */
    public const GOES_WITH = [
        'products' => ['barcodes.product_id', 'customer_prices.product_id', 'product_variants.product_id', 'stocks.product_id'],
        'suppliers' => [],
        'customers' => ['customer_prices.customer_id', 'loyalty_otps.customer_id'],
        'employees' => ['hr_announcement_reads.employee_id', 'hr_leave_ledger.employee_id', 'hr_shift_roster.employee_id', 'incentive_targets.employee_id'],
        'users' => ['notification_devices.user_id', 'notification_preferences.user_id', 'notification_receipts.user_id', 'pos_checkout_requests.user_id', 'user_store_access.user_id'],
        'transports' => [],
        'taxes' => ['tax_slabs.tax_id'],
        'hr_departments' => ['hr_salary_structure_lines.structure_id'],
    ];

    /** @return array{message: string, data: array{switched_off: bool}} */
    public function delete(Model $record): array
    {
        return DB::transaction(function () use ($record) {
            // Locked before the check: a bill line being saved for it right now is waited for, and then seen.
            $record = $record->newQueryWithoutScopes()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            $name = '"'.($record->getAttributes()['name'] ?? $record->getAttributes()['value'] ?? $record->getAttributes()['config_value'] ?? $record->getAttributes()['code'] ?? 'This record').'"';
            $used = $this->isUsed($record);
            if (! $used && ! $this->onTwoServers($record)) {
                $record->delete();

                return ['message' => "$name deleted.", 'data' => ['switched_off' => false]];
            }
            $wasActive = (bool) $record->getAttribute('is_active');
            $record->forceFill(['is_active' => false])->save();
            $why = $used ? 'is used in other records' : 'is also on this store\'s second server';

            return ['message' => $wasActive ? "$name $why, so it was switched off instead of deleted." : "$name $why, so it cannot be deleted. It is switched off already.",
                'data' => ['switched_off' => true]];
        });
    }

    public function isUsed(Model $record): bool
    {
        $id = $record->getKey();
        foreach (self::USED_IN[$record->getTable()] as $place) {
            [$table, $column] = explode('.', $place);
            if (DB::table($table)->where($column, $id)->exists()) {
                return true;
            }
        }

        return match ($record->getTable()) {
            'products' => DB::table('stocks')->where('product_id', $id)->where('quantity', '<>', 0)->exists(),
            'suppliers' => $this->hasAccount('supplier', $id),
            'customers' => (float) $record->getAttribute('current_balance') !== 0.0 || $this->hasAccount('customer', $id),
            default => false,
        };
    }

    /** Opening bills, an opening balance or voucher lines of a supplier or customer. */
    private function hasAccount(string $type, int $id): bool
    {
        return DB::table('opening_bills')->where('party_type', $type)->where('party_id', $id)->exists()
            || DB::table('ledger_accounts')->where('party_type', $type)->where('party_id', $id)
                ->where(fn ($q) => $q->where('opening_balance', '<>', 0)
                    ->orWhereExists(fn ($line) => $line->select(DB::raw(1))->from('voucher_lines')->whereColumn('voucher_lines.ledger_account_id', 'ledger_accounts.id')))
                ->exists();
    }

    /** With an on-premises server, the other side may have bills for it that have not arrived here yet. */
    private function onTwoServers(Model $record): bool
    {
        // A login can work in several stores, so any paired store here counts for it.
        $storeId = $record instanceof User ? null : ($record->getAttributes()['store_id'] ?? $record->getAttributes()['company_id'] ?? null);

        return CaptureSyncOutbox::storeSyncs($storeId === null ? null : (int) $storeId);
    }
}
