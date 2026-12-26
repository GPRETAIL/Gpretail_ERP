<?php

namespace App\Services\Settings;

use App\Models\Agent;
use App\Models\BackupRestore;
use App\Models\Customer;
use App\Models\CustomerOrder;
use App\Models\CustomerPrice;
use App\Models\DealerInvoice;
use App\Models\DealerReceipt;
use App\Models\DirectPurchase;
use App\Models\Employee;
use App\Models\GiftCredit;
use App\Models\InventoryEntry;
use App\Models\LedgerAccount;
use App\Models\OpeningBill;
use App\Models\PhysicalStock;
use App\Models\PosSale;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\StockOutward;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Tax;
use App\Models\Transport;
use App\Models\TransportEntry;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Auth\LoginSessions;
use App\Services\Documents\DocumentNumberService;
use App\Services\Sales\GiftCreditService;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use WeakMap;

/**
 * Settings > Change Log. Writes one entry for every deleted, cancelled or edited document, with a copy of how it was,
 * and for every change of a price, tax rate, credit limit, bank account, login or role, with the old and new value.
 *
 * Deletes, cancels and master changes are noticed by themselves (observe). An edit of a document is run through
 * edit(), and keep() is called where a document's lines are deleted before the document itself.
 * Passwords and PINs are never written, only that they changed. Bank account numbers, and the numbers a bill can be paid
 * with (gift voucher, credit note, coupon), are written with their last 4 characters only, or without their secret code. No screen changes or removes an entry.
 */
class ChangeLog
{
    public const ACTIONS = ['deleted' => 'Deleted', 'cancelled' => 'Cancelled', 'changed' => 'Changed', 'switched_off' => 'Switched off',
        'switched_on' => 'Switched on', 'added' => 'Added', 'restored' => 'Backup restored'];

    /** Where it was done. */
    public const SOURCES = ['web' => 'Website', 'mobile' => 'Mobile app', 'staff' => 'Staff app', 'failover' => 'Counter (cloud failover)', 'sync' => 'Other server', 'system' => 'The app itself'];

    /** Kept as a whole: [name, number, amount, lines => [title => [table, its column for this document]], not worth noting when edited]. */
    public const DOCUMENTS = [
        'pos_sales' => ['POS bill', 'invoice_no', 'grand_total', ['Items' => ['pos_sale_items', 'pos_sale_id'], 'Payments' => ['pos_payments', 'pos_sale_id']]],
        'dealer_invoices' => ['Dealer invoice', 'invoice_no', 'grand_total', ['Items' => ['dealer_invoice_items', 'dealer_invoice_id'], 'Payments' => ['dealer_invoice_payments', 'dealer_invoice_id']]],
        'dealer_receipts' => ['Dealer receipt', 'receipt_no', 'amount', ['Invoices paid' => ['dealer_receipt_items', 'dealer_receipt_id']]],
        'gift_credits' => ['Gift voucher, coupon or credit note', 'number', 'original_amount', []],
        'direct_purchases' => ['Direct purchase', 'invoice_no', 'total_amount', ['Items' => ['direct_purchase_items', 'direct_purchase_id']],
            ['company_name', 'purchase_date', 'subtotal', 'tax_amount', 'discount_amount', 'total_amount', 'purchase_order_id']],
        'inventory_entries' => ['Inventory entry', 'entry_no', 'total_amount', ['Items' => ['inventory_entry_items', 'inventory_entry_id']]],
        'purchase_invoices' => ['Purchase invoice', 'invoice_no', 'grand_total', ['Items' => ['purchase_invoice_items', 'purchase_invoice_id']]],
        'purchase_returns' => ['Purchase return', 'return_no', 'total_amount', ['Items' => ['purchase_return_items', 'purchase_return_id']]],
        'stock_outwards' => ['Stock transfer', 'outward_no', null, ['Items' => ['stock_outward_items', 'stock_outward_id']]],
        'purchase_orders' => ['Purchase order', 'po_no', 'total_amount', ['Items' => ['purchase_order_items', 'purchase_order_id']]],
        'customer_orders' => ['Customer order', 'order_no', 'net_amount', ['Items' => ['customer_order_items', 'customer_order_id'], 'Messages' => ['customer_order_communications', 'customer_order_id']]],
        'transport_entries' => ['Transport entry', 'lr_no', 'freight_charges', ['Issues' => ['transport_issues', 'transport_entry_id'], 'Receipts' => ['transport_receipts', 'transport_entry_id']]],
        'vouchers' => ['Voucher', 'voucher_no', 'amount', ['Lines' => ['voucher_lines', 'voucher_id']]],
        'opening_bills' => ['Opening bill', 'bill_no', 'amount', []],
        'physical_stocks' => ['Physical stock audit', 'audit_no', null, []],
    ];

    /** Only these fields are followed, and only they are in the copy of a deleted record: [name, column => what the page calls it]. */
    public const MASTERS = [
        'products' => ['Product', ['name' => 'Name', 'code' => 'Code', 'selling_price' => 'Selling price', 'mrp' => 'MRP', 'discount_mode' => 'Discount type',
            'discount_mode_value' => 'Discount', 'daily_price' => 'Daily price', 'daily_price_value' => 'Daily price amount', 'tax_id' => 'Tax', 'sales_tax_id' => 'Sales tax',
            'purchase_tax_id' => 'Purchase tax', 'cess' => 'Cess', 'cess_value' => 'Cess amount', 'hsn_code' => 'HSN code', 'is_active' => 'Active']],
        'product_variants' => ['Product size or colour', ['selling_price' => 'Selling price', 'mrp' => 'MRP']],
        'customer_prices' => ['Special price', ['price' => 'Price']],
        'taxes' => ['Tax', ['name' => 'Name', 'code' => 'Code', 'type' => 'Type', 'rate' => 'Rate', 'cgst_rate' => 'CGST', 'sgst_rate' => 'SGST', 'igst_rate' => 'IGST',
            'is_sales_tax' => 'Used for sales', 'is_purchase_tax' => 'Used for purchases',
            'sales_price_includes_tax' => 'Sales price includes tax', 'purchase_cost_includes_tax' => 'Purchase cost includes tax', 'is_active' => 'Active']],
        'customers' => ['Customer', ['name' => 'Name', 'phone' => 'Phone', 'gstin' => 'GSTIN', 'support_credit' => 'Sells on credit', 'credit_limit' => 'Credit limit',
            'credit_days' => 'Credit days', 'bank_account_name' => 'Bank account name', 'account_no_ifsc' => 'Account number and IFSC', 'is_active' => 'Active']],
        'suppliers' => ['Supplier', ['name' => 'Name', 'phone' => 'Phone', 'gstin' => 'GSTIN', 'pan' => 'PAN', 'opening_balance' => 'Opening balance',
            'master_details.bank_id' => 'Bank', 'master_details.bank_branch' => 'Bank branch', 'master_details.bank_account_name' => 'Bank account name',
            'master_details.account_no' => 'Account number', 'master_details.ifsc' => 'IFSC', 'master_details.limit_amount' => 'Credit limit',
            'master_details.payment_credit_days' => 'Credit days', 'is_active' => 'Active']],
        'agents' => ['Agent', ['name' => 'Name', 'phone' => 'Phone', 'commission_rate' => 'Commission rate', 'commission_amt' => 'Commission amount', 'commission_pct' => 'Commission %',
            'bank_id' => 'Bank', 'bank_account_name' => 'Bank account name', 'account_no' => 'Account number', 'ifsc' => 'IFSC', 'is_active' => 'Active']],
        'users' => ['Login', ['name' => 'Name', 'username' => 'Username', 'email' => 'Email', 'phone' => 'Phone', 'role' => 'Role', 'store_id' => 'Store', 'counter_id' => 'Counter',
            'web_access' => 'Website', 'mobile_access' => 'Mobile app', 'password' => 'Password', 'approval_pin_hash' => 'Approval PIN',
            'page_permissions' => 'Page rights', 'module_permissions' => 'Module rights', 'is_active' => 'Active']],
        'roles' => ['Role', ['name' => 'Name', 'display_name' => 'Shown as', 'description' => 'Description']],
        'ledger_accounts' => ['Ledger', ['name' => 'Name', 'group_code' => 'Group', 'opening_balance' => 'Opening balance', 'is_active' => 'Active']],
        'employees' => ['Employee', ['name' => 'Name', 'code' => 'Code', 'phone' => 'Phone', 'salary' => 'Salary', 'master_details.bank_id' => 'Bank',
            'master_details.bank_account_name' => 'Bank account name', 'master_details.bank_account_no' => 'Account number', 'master_details.bank_ifsc' => 'IFSC',
            'master_details.pan_number' => 'PAN', 'master_details.pf_no' => 'PF number', 'master_details.pf_uan' => 'PF UAN', 'master_details.esi_no' => 'ESI number', 'is_active' => 'Active']],
        'transports' => ['Transport', ['name' => 'Name', 'code' => 'Code', 'phone' => 'Phone', 'is_active' => 'Active']],
        'stores' => ['Store', ['name' => 'Name', 'code' => 'Code', 'gstin' => 'GSTIN', 'bank_account_name' => 'Bank account name', 'account_no' => 'Account number', 'ifsc' => 'IFSC', 'is_active' => 'Active']],
    ];

    /** Entries written by hand, because nothing is saved through a record there. */
    public const OTHERS = ['barcodes' => 'Label price', 'approval_limits' => 'Approval limits', 'backup_restores' => 'Backup', 'messaging_keys' => 'Messaging key'];

    /** Records whose first entry matters too: a new login, or a special price given to a customer. */
    private const NEW_ONES = ['users', 'customer_prices', 'roles'];

    /** A price that was not set before is a new product, not a price change. */
    private const PRICES = ['products.selling_price', 'products.mrp', 'product_variants.selling_price', 'product_variants.mrp'];

    private const SECRETS = ['password', 'approval_pin_hash'];

    /** Bank accounts and an employee's own numbers: compared in full, written with the last 4 characters only. */
    private const LAST_FOUR = ['account_no', 'account_no_ifsc', 'master_details.account_no', 'master_details.bank_account_no', 'master_details.pan_number', 'master_details.pf_no', 'master_details.pf_uan', 'master_details.esi_no'];

    private const RIGHTS = ['page_permissions', 'module_permissions'];

    private const CANCELLED = ['CANCELLED', 'CANCELED', 'VOID', 'REVERSING'];

    /** Not a change someone made to the document: bookkeeping, or a step of the usual work (labels printed, bill paid). */
    private const NOT_AN_EDIT = ['id', 'uuid', 'created_at', 'updated_at', 'created_by', 'invoice_workflow_status', 'stock_applied', 'paid_amount', 'payment_status', 'workflow'];

    /** A number that points at another record, and where its name is. */
    private const NAMES = [
        'product_id' => ['products', 'name'], 'received_product_id' => ['products', 'name'], 'customer_id' => ['customers', 'name'], 'supplier_id' => ['suppliers', 'name'],
        'store_id' => ['stores', 'name'], 'company_id' => ['stores', 'name'], 'source_store_id' => ['stores', 'name'], 'target_store_id' => ['stores', 'name'],
        'user_id' => ['users', 'name'], 'created_by' => ['users', 'name'], 'cancelled_by' => ['users', 'name'], 'received_by' => ['users', 'name'], 'approved_by' => ['users', 'name'],
        'salesman_id' => ['employees', 'name'], 'sales_man_id' => ['employees', 'name'], 'tax_id' => ['taxes', 'name'], 'sales_tax_id' => ['taxes', 'name'], 'purchase_tax_id' => ['taxes', 'name'],
        'brand_id' => ['brands', 'name'], 'transport_id' => ['transports', 'name'], 'transport_entry_id' => ['transport_entries', 'lr_no'], 'ledger_account_id' => ['ledger_accounts', 'name'],
        'barcode_id' => ['barcodes', 'barcode'], 'dealer_invoice_id' => ['dealer_invoices', 'invoice_no'], 'purchase_invoice_id' => ['purchase_invoices', 'invoice_no'],
        'purchase_order_id' => ['purchase_orders', 'po_no'], 'bank_id' => ['system_configurations', 'value'], 'counter_id' => ['system_configurations', 'value'],
        'variant_id' => ['product_variants', 'sku'],
    ];

    /** @var WeakMap<Model, array{record: array<string, mixed>, lines: array<string, list<array<string, mixed>>>, names: array<string, array<int, string>>}>|null */
    private static ?WeakMap $kept = null;

    public static function observe(): void
    {
        foreach ([PosSale::class, DealerInvoice::class, DealerReceipt::class, GiftCredit::class, DirectPurchase::class, InventoryEntry::class, PurchaseInvoice::class, PurchaseReturn::class,
            StockOutward::class, PurchaseOrder::class, CustomerOrder::class, TransportEntry::class, Voucher::class, OpeningBill::class, PhysicalStock::class] as $document) {
            Event::listen("eloquent.updated: $document", self::cancelled(...));
            Event::listen("eloquent.deleting: $document", fn (Model $record) => self::keep($record, onlyIfNew: true));
            Event::listen("eloquent.deleted: $document", self::deleted(...));
        }
        foreach ([Product::class, ProductVariant::class, CustomerPrice::class, Tax::class, Customer::class, Supplier::class, Agent::class, User::class, Role::class,
            LedgerAccount::class, Employee::class, Transport::class, Store::class] as $master) {
            Event::listen("eloquent.created: $master", self::added(...));
            Event::listen("eloquent.updated: $master", self::updated(...));
            Event::listen("eloquent.deleted: $master", self::removed(...));
        }
        Event::listen('eloquent.created: '.BackupRestore::class, self::restored(...));
    }

    /** What an entry is about, for the list and its filter. */
    public static function subjects(): array
    {
        return [...array_map(fn ($about) => $about[0], self::DOCUMENTS), ...array_map(fn ($about) => $about[0], self::MASTERS), ...self::OTHERS];
    }

    // ── Documents ───────────────────────────────────────────────────────────

    /** Remembers how the document is now. Called before its lines are removed; the entry is written when it is deleted. */
    public static function keep(Model $document, bool $onlyIfNew = false): void
    {
        self::$kept ??= new WeakMap;
        if ($onlyIfNew && isset(self::$kept[$document])) {
            return;
        }
        if ($copy = self::copy($document)) {
            self::$kept[$document] = $copy;
        }
    }

    /**
     * Runs an edit of a document. What it changed is written with a copy of how the document was, in one transaction.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function edit(Model $document, Closure $work): mixed
    {
        return DB::transaction(function () use ($document, $work) {
            $before = self::copy($document);
            $result = $work();
            $after = $before ? self::copy($document) : null;
            if ($before && $after && $changes = self::difference($document, $before, $after)) {
                self::document('changed', $document, $before, $changes);
            }

            return $result;
        });
    }

    private static function cancelled(Model $document): void
    {
        $now = strtoupper((string) $document->getAttribute('status'));
        $was = strtoupper((string) $document->getRawOriginal('status'));
        if ($now === $was || ! in_array($now, self::CANCELLED, true) || in_array($was, self::CANCELLED, true) || ! $copy = self::copy($document)) {
            return;
        }
        $copy['record']['status'] = $document->getRawOriginal('status');
        $reason = trim((string) ($document->getAttributes()['cancel_reason'] ?? ''));
        self::document('cancelled', $document, $copy, [self::change('Status', $was, $now), ...($reason === '' ? [] : [self::change('Reason', null, $reason)])]);
    }

    private static function deleted(Model $document): void
    {
        $copy = self::$kept[$document] ?? null;
        unset(self::$kept[$document]);
        self::document('deleted', $document, $copy);
    }

    private static function document(string $action, Model $document, ?array $copy, array $changes = []): void
    {
        [, $number, $amount] = self::DOCUMENTS[$document->getTable()];
        $record = ($copy['record'] ?? []) + $document->getRawOriginal();
        if ($document instanceof GiftCredit) {
            $record[$number] = self::voucherNumber((string) $record[$number]);
            $copy = $copy ? [...$copy, 'record' => [...$copy['record'], $number => $record[$number]]] : null;
        }
        self::write($action, $document->getTable(), (int) $document->getKey(), (string) ($record[$number] ?? $record['purchase_no'] ?? ''), $changes, $copy,
            $amount === null ? null : (float) ($record[$amount] ?? 0), self::storeOf($record));
    }

    /**
     * The document as it is in the database, with its lines and the names of what it points at. Locked, so nothing changes in between.
     *
     * @return array{record: array<string, mixed>, lines: array<string, list<array<string, mixed>>>, names: array<string, array<int, string>>}|null
     */
    private static function copy(Model $document): ?array
    {
        $table = $document->getTable();
        $row = DB::table($table)->where('id', $document->getKey())->lockForUpdate()->first();
        if (! $row) {
            return null;
        }
        $record = self::filled((array) $row, []);
        $lines = [];
        foreach (self::DOCUMENTS[$table][3] as $title => [$child, $column]) {
            $rows = DB::table($child)->where($column, $document->getKey())->orderBy('id')->get();
            $lines[$title] = $rows->map(fn ($line) => self::filled((array) $line, ['id', $column, 'created_at', 'updated_at']))->all();
            // A payment with a gift voucher, credit note or coupon has its number as the reference.
            foreach ($child === 'pos_payments' ? $lines[$title] : [] as $index => $payment) {
                if (isset($payment['reference_no']) && in_array($payment['payment_mode'] ?? null, GiftCreditService::PAYMENT_MODE, true)) {
                    $lines[$title][$index]['reference_no'] = self::voucherNumber((string) $payment['reference_no']);
                }
            }
        }
        // An invoice of the Warehouse > Invoice page keeps its rows inside the invoice.
        if ($own = $record['master_details']['warehouse_items'] ?? null) {
            $lines['Items'] = [...$lines['Items'] ?? [], ...$own];
            unset($record['master_details']['warehouse_items']);
        }
        $lines = array_filter($lines);

        return ['record' => $record, 'lines' => $lines, 'names' => self::names([$record, $record['master_details'] ?? [], ...array_merge([], ...array_values($lines))])];
    }

    /** Without the empty columns, and with JSON columns opened. */
    private static function filled(array $row, array $without): array
    {
        $filled = [];
        foreach (array_diff_key($row, array_flip($without)) as $column => $value) {
            if (is_string($value) && in_array($value[0] ?? '', ['{', '['], true) && is_array($opened = json_decode($value, true))) {
                $value = array_filter($opened, fn ($item) => $item !== null && $item !== '');
            }
            if ($value !== null && $value !== '' && $value !== []) {
                $filled[$column] = $value;
            }
        }

        return $filled;
    }

    /** @return array<string, array<int, string>> column => id => name */
    private static function names(array $rows): array
    {
        $names = [];
        foreach (self::NAMES as $column => $_) {
            $ids = array_values(array_unique(array_filter(array_map('intval', array_filter(array_column($rows, $column), is_scalar(...))))));
            if ($ids && $found = self::namesOf($column, $ids)) {
                $names[$column] = $found;
            }
        }

        return $names;
    }

    /** @return array<int, string> */
    private static function namesOf(string $column, array $ids): array
    {
        if ($column === 'variant_id') {
            // A size says more than the number of the variant.
            return DB::table('product_variants as v')->leftJoin('sizes as s', 's.id', '=', 'v.size_id')->whereIn('v.id', $ids)
                ->get(['v.id', 's.name', 'v.sku'])->mapWithKeys(fn ($row) => [(int) $row->id => (string) ($row->name ?: $row->sku)])->filter()->all();
        }
        [$table, $name] = self::NAMES[$column];

        $name = $table === 'system_configurations' ? DB::raw('COALESCE(value, config_value) as name') : "$name as name";

        return DB::table($table)->whereIn('id', $ids)->get(['id', $name])->mapWithKeys(fn ($row) => [(int) $row->id => (string) $row->name])->filter()->all();
    }

    /** @return list<array{field: string, from: ?string, to: ?string}> */
    private static function difference(Model $document, array $before, array $after): array
    {
        $skip = array_flip([...self::NOT_AN_EDIT, ...self::DOCUMENTS[$document->getTable()][4] ?? []]);
        $casts = $document->getCasts();
        $fields = fn (array $copy) => array_diff_key([...$copy['record'], ...$copy['record']['master_details'] ?? []], $skip, ['master_details' => 1]);
        [$old, $new] = [$fields($before), $fields($after)];
        $changes = [];
        foreach ($old + $new as $column => $_) {
            [$from, $to] = array_map(fn (array $side) => isset($side[0][$column]) && str_starts_with((string) ($casts[$column] ?? ''), 'decimal')
                ? self::money($side[0][$column]) : self::readable($column, $side[0][$column] ?? null, $side[1]['names']), [[$old, $before], [$new, $after]]);
            if ($from !== $to) {
                $changes[] = self::change(self::label($column), $from, $to);
            } elseif (is_array($old[$column] ?? null) && $old[$column] != ($new[$column] ?? null)) {
                $changes[] = self::change(self::label($column), $from, 'changed');
            }
        }
        [$old, $new] = [self::lines($before), self::lines($after)];
        foreach ($old + $new as $line => $_) {
            if (($old[$line] ?? null) !== ($new[$line] ?? null)) {
                $changes[] = self::change($line, $old[$line] ?? null, $new[$line] ?? null);
            }
        }

        return $changes;
    }

    /** Each line of a document in words: "Shirt 40" => "5 x 200.00, total 1000.00". Two lines of one item are named together. */
    private static function lines(array $copy): array
    {
        $texts = [];
        foreach (array_diff_key($copy['lines'], ['Messages' => 1]) as $rows) {
            foreach ($rows as $index => $row) {
                $name = $row['product_name'] ?? $copy['names']['product_id'][$row['product_id'] ?? 0] ?? $copy['names']['ledger_account_id'][$row['ledger_account_id'] ?? 0]
                    ?? $row['payment_mode'] ?? $row['mode'] ?? $row['type'] ?? $row['issue_no'] ?? $row['receipt_no'] ?? 'Line '.($index + 1);
                $size = $row['size'] ?? $row['size_name'] ?? $copy['names']['variant_id'][$row['variant_id'] ?? 0] ?? '';
                $texts[trim("$name $size")][] = self::line($row);
            }
        }

        return array_map(fn (array $same) => implode('; ', $same), $texts);
    }

    private static function line(array $row): string
    {
        $first = fn (array $columns) => array_values(array_filter(array_map(fn ($column) => $row[$column] ?? null, $columns), fn ($value) => (float) $value !== 0.0))[0] ?? null;
        $quantity = $first(['qty', 'quantity']);
        $rate = $first(['cost', 'unit_price', 'rate', 'unit_cost', 'cost_price', 'price']);
        $words = $quantity === null ? [] : [(float) $quantity.($rate === null ? '' : ' x '.self::money($rate))];
        foreach (['price' => 'price', 'debit' => 'debit', 'credit' => 'credit', 'discount' => 'discount', 'tax_amount' => 'tax'] as $column => $word) {
            if ((float) ($row[$column] ?? 0) !== 0.0 && ! ($column === 'price' && $row[$column] == $rate)) {
                $words[] = $word.' '.self::money($row[$column]);
            }
        }
        if ($total = $first(['amount', 'total', 'total_price', 'net_amount', 'amount_paid'])) {
            $words[] = ($words ? 'total ' : '').self::money($total);
        }

        return implode(', ', $words) ?: 'no amount';
    }

    // ── Masters ─────────────────────────────────────────────────────────────

    private static function added(Model $record): void
    {
        $table = $record->getTable();
        if (! in_array($table, self::NEW_ONES, true) || ! auth()->user()) {
            return; // Seeds, imports and the first setup of a server are not something a person did here.
        }
        $changes = [];
        foreach (array_diff_key(self::MASTERS[$table][1], array_flip([...self::SECRETS, ...self::RIGHTS, 'is_active'])) as $field => $label) {
            if (($value = self::value($record, $field, $record->getAttributes())) !== null) {
                $changes[] = self::change($label, null, $value);
            }
        }
        self::write('added', $table, (int) $record->getKey(), self::nameOf($record), $changes, null, null, self::storeOf($record->getAttributes()));
    }

    private static function updated(Model $record): void
    {
        $table = $record->getTable();
        $changes = [];
        foreach (self::MASTERS[$table][1] as $field => $label) {
            if (! $record->wasChanged(explode('.', $field)[0])) {
                continue;
            }
            if (in_array($field, self::SECRETS, true)) {
                $changes[$field] = self::change($label, null, 'changed');
            } elseif (in_array($field, self::RIGHTS, true)) {
                array_push($changes, ...self::rights($label, $record->getRawOriginal($field), $record->getAttributes()[$field] ?? null));
            } else {
                $from = self::value($record, $field, $record->getRawOriginal());
                $to = self::value($record, $field, $record->getAttributes());
                if ($from !== $to && ! ((float) $from === 0.0 && in_array("$table.$field", self::PRICES, true))) {
                    $changes[$field] = self::change($label, self::shown($field, $from), self::shown($field, $to));
                }
            }
        }
        if ($changes) {
            $action = array_keys($changes) === ['is_active'] ? ($changes['is_active']['to'] === 'Yes' ? 'switched_on' : 'switched_off') : 'changed';
            self::write($action, $table, (int) $record->getKey(), self::nameOf($record), array_values($changes), null, null, self::storeOf($record->getAttributes()));
        }
    }

    private static function removed(Model $record): void
    {
        $table = $record->getTable();
        $copy = [];
        foreach (array_diff_key(self::MASTERS[$table][1], array_flip([...self::SECRETS, ...self::RIGHTS])) as $field => $label) {
            $copy[$label] = self::shown($field, self::value($record, $field, $record->getRawOriginal()));
        }
        self::write('deleted', $table, (int) $record->getKey(), self::nameOf($record), [], ['record' => array_filter($copy, fn ($value) => $value !== null), 'lines' => [], 'names' => []],
            null, self::storeOf($record->getRawOriginal()));
    }

    private static function restored(BackupRestore $restore): void
    {
        if ($restore->getAttribute('status') !== 'success') {
            return;
        }
        $rows = (int) ($restore->getAttribute('summary')['restoredRows'] ?? 0);
        self::write('restored', 'backup_restores', (int) $restore->getKey(), (string) DB::table('backups')->where('id', $restore->getAttribute('backup_id'))->value('file_name'),
            [self::change('Rows written', null, (string) $rows)], null, null, (int) $restore->getAttribute('target_company_id') ?: null);
    }

    /** One line for each page whose rights changed. */
    private static function rights(string $label, ?string $before, ?string $after): array
    {
        [$old, $new] = [json_decode((string) $before, true), json_decode((string) $after, true)];
        if (! is_array($old) || ! is_array($new)) {
            $words = fn ($rights) => is_array($rights) ? count(array_filter($rights, fn ($one) => self::allowed($one) !== null)).' chosen' : 'The usual ones of the role';

            return is_array($old) === is_array($new) ? [] : [self::change($label, $words($old), $words($new))];
        }
        $changes = [];
        foreach ($old + $new as $page => $_) {
            [$from, $to] = [self::allowed($old[$page] ?? null), self::allowed($new[$page] ?? null)];
            if ($from !== $to) {
                $changes[] = self::change("$label: $page", $from ?? 'none', $to ?? 'none');
            }
        }

        return $changes;
    }

    private static function allowed(mixed $rights): ?string
    {
        return is_array($rights) ? (implode(', ', array_keys(array_filter($rights))) ?: null) : null;
    }

    /** A followed field in words, from the raw columns of the record. */
    private static function shown(string $field, ?string $value): ?string
    {
        if ($value === null || ! in_array($field, self::LAST_FOUR, true)) {
            return $value;
        }
        // A customer's account number and IFSC are typed in one box. The IFSC names a branch, not the account.
        if ($field === 'account_no_ifsc' && preg_match('/\b[A-Z]{4}0[A-Z0-9]{6}\b/i', $value, $ifsc)) {
            $account = trim(str_replace($ifsc[0], '', $value), " \t\n\r/,;:|-");

            return $account === '' ? "IFSC $ifsc[0]" : self::lastFour($account).", IFSC $ifsc[0]";
        }

        return self::lastFour($value);
    }

    /** A gift voucher, credit note or coupon number without its secret code. One from before the code shows its last 4 characters only. */
    private static function voucherNumber(string $number): string
    {
        $open = DocumentNumberService::withoutCode($number);

        return $open !== $number ? $open : self::lastFour($number);
    }

    private static function lastFour(string $value): string
    {
        return mb_strlen($value) > 4 ? 'ends with '.mb_substr($value, -4) : 'set'; // a short one would be shown whole
    }

    private static function value(Model $record, string $field, array $columns): ?string
    {
        [$column, $inside] = [...explode('.', $field, 2), null];
        $value = $columns[$column] ?? null;
        if ($inside !== null) {
            return self::readable($inside, (is_array($value) ? $value : json_decode((string) $value, true))[$inside] ?? null);
        }
        $cast = (string) ($record->getCasts()[$column] ?? '');
        if ($value === null || $value === '') {
            return null;
        }

        return match (true) {
            str_starts_with($cast, 'decimal'), $cast === 'float' => self::money($value),
            $cast === 'boolean' => $value ? 'Yes' : 'No',
            default => self::readable($column, $value),
        };
    }

    // ── Words ───────────────────────────────────────────────────────────────

    /** @param array<string, array<int, string>>|null $names */
    private static function readable(string $column, mixed $value, ?array $names = null): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (is_array($value)) {
            return count($value).' set';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (isset(self::NAMES[$column]) && is_numeric($value)) {
            return ($names === null ? self::namesOf($column, [(int) $value]) : $names[$column] ?? [])[(int) $value] ?? "No. $value";
        }

        return (string) $value;
    }

    private static function label(string $column): string
    {
        return match ($column) {
            'lr_no' => 'LR number', 'lr_date' => 'LR date', 'po_no' => 'PO number', 'igst' => 'IGST', 'i_discount' => 'IGST discount',
            'pur_discount_perc' => 'Purchase discount %', 'pur_discount' => 'Purchase discount',
            default => Str::ucfirst(str_replace('_', ' ', (string) preg_replace(['/_id$/', '/_no$/'], ['', '_number'], $column))),
        };
    }

    public static function nameOf(Model $record): string
    {
        $row = $record->getAttributes();
        if ($record instanceof CustomerPrice) {
            return implode(', ', array_filter([self::readable('customer_id', $row['customer_id'] ?? null), self::readable('product_id', $row['product_id'] ?? null), self::readable('variant_id', $row['variant_id'] ?? null)]));
        }
        if ($record instanceof ProductVariant) {
            return trim(self::readable('product_id', $row['product_id'] ?? null).' '.self::readable('variant_id', $record->getKey()));
        }
        $name = (string) ($row['name'] ?? $row['code'] ?? '');
        $code = (string) ($row['code'] ?? $row['username'] ?? '');

        return $code === '' || $code === $name ? $name : "$name ($code)";
    }

    private static function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /** @return array{field: string, from: ?string, to: ?string} */
    public static function change(string $field, ?string $from, ?string $to): array
    {
        return ['field' => $field, 'from' => $from, 'to' => $to];
    }

    // ── The entry ───────────────────────────────────────────────────────────

    private static function storeOf(array $row): ?int
    {
        $store = $row['store_id'] ?? $row['source_store_id'] ?? $row['company_id'] ?? null;

        return $store === null ? null : (int) $store;
    }

    /** @param list<array{field: string, from: ?string, to: ?string}> $changes */
    public static function write(string $action, string $subject, ?int $recordId, string $label, array $changes = [], ?array $copy = null, ?float $amount = null, ?int $storeId = null): void
    {
        $user = auth()->user();
        // The first migrations of a new server save records before this table is there.
        if (! $user && ! Schema::hasTable('audit_logs')) {
            return;
        }
        $request = $user || ! app()->runningInConsole() ? request() : null;
        /** @var mixed $token a person signed in without a stored token has another kind */
        $token = $user instanceof User ? $user->currentAccessToken() : null;
        // A deleted store cannot show its own entry, so another store of the same person gets it.
        $storeId ??= $subject === 'stores' ? $recordId : null;
        $gone = $subject === 'stores' && $action === 'deleted' ? $recordId : 0;
        $places = [$storeId, $request?->attributes->get('store_context_id'), $user?->store_id, ...(array) $request?->attributes->get('store_context_ids')];
        DB::table('audit_logs')->insert([
            'uuid' => (string) Str::uuid7(), 'store_id' => array_values(array_filter($places, fn ($id) => $id && (int) $id !== $gone))[0] ?? null,
            'user_id' => $user?->id, 'user_name' => $user ? Str::limit($user->name ?: $user->username, 250, '') : null,
            'action' => $action, 'subject' => $subject, 'record_id' => $recordId, 'label' => Str::limit($label, 250, ''), 'amount' => $amount,
            'field_changes' => $changes ? json_encode($changes, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) : null,
            'document' => $copy ? json_encode($copy, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) : null,
            'ip_address' => $request?->ip(), 'created_at' => now(),
            'source' => match (true) {
                (bool) $request?->attributes->get('authenticated_sync_replay') => 'sync',
                ! $user => 'system',
                $token instanceof PersonalAccessToken => LoginSessions::client($token),
                default => 'web',
            },
        ]);
    }
}
