<?php

namespace Tests\Feature\Settings;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Barcode;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\GiftCredit;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreLocalNode;
use App\Models\Tax;
use App\Models\User;
use App\Services\Accounting\ChartOfAccounts;
use App\Services\Settings\ChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Who deleted, cancelled or changed what: every document leaves a full copy, and no password is ever written down. */
class ChangeLogTest extends TestCase
{
    use RefreshDatabase;

    private array $item;

    private Store $store;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(2);
        [$this->store, $this->user, $this->item] = [$fixture['store'], $fixture['user'], $fixture['items'][0]];
        Sanctum::actingAs($this->user);
    }

    private function entry(string $subject, string $action): AuditLog
    {
        $entries = AuditLog::where(compact('subject', 'action'))->get();
        $this->assertCount(1, $entries, "$subject $action: ".DB::table('audit_logs')->get(['subject', 'action', 'label'])->toJson());

        return $entries[0];
    }

    /** @return array<string, string> field => "old > new" */
    private function changes(AuditLog $entry): array
    {
        return collect($entry->field_changes)->mapWithKeys(fn ($change) => [$change['field'] => ($change['from'] ?? '-').' > '.($change['to'] ?? '-')])->all();
    }

    private function sell(int $quantity = 2): int
    {
        return $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 100 * $quantity,
            'items' => [[...$this->item, 'qty' => $quantity]]])->assertCreated()->json('data.id');
    }

    private function supplier(array $more = []): int
    {
        return $this->postJson('/api/suppliers', ['name' => 'Sri Textiles', ...$more])->assertCreated()->json('data.id');
    }

    private function purchase(): int
    {
        return $this->postJson('/api/direct-purchases', $this->purchaseBody())->assertCreated()->json('data.id');
    }

    private function purchaseBody(int $quantity = 5, float $cost = 100): array
    {
        return ['companyId' => $this->store->id, 'purchaseType' => 'Direct', 'invoiceNo' => 'B-77', 'invoiceDate' => '2026-12-01', 'supplierId' => DB::table('suppliers')->value('id') ?? $this->supplier(),
            'billValue' => $quantity * $cost, 'total' => $quantity * $cost,
            'items' => [['sNo' => 1, 'productId' => $this->item['productId'], 'productName' => 'Cotton shirt', 'size' => '40', 'qty' => $quantity, 'cost' => $cost, 'price' => 200, 'amount' => $quantity * $cost]]];
    }

    public function test_a_cancelled_bill_leaves_who_when_and_the_whole_bill(): void
    {
        $sale = $this->sell();
        $bill = DB::table('pos_sales')->find($sale);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->deleteJson("/api/pos-sales/$sale")->assertOk();

        $entry = $this->entry('pos_sales', 'deleted');
        $this->assertSame([$this->store->id, $this->user->id, $this->user->name, $sale, $bill->invoice_no, 200.0, 'web'],
            [$entry->store_id, $entry->user_id, $entry->user_name, $entry->record_id, $entry->label, $entry->amount, $entry->source]);
        $this->assertNotNull($entry->ip_address);
        $this->assertSame($bill->invoice_no, $entry->document['record']['invoice_no']);
        $this->assertEquals([2, 100], [$entry->document['lines']['Items'][0]['quantity'], $entry->document['lines']['Items'][0]['selling_price']]);
        $this->assertEquals(200, $entry->document['lines']['Payments'][0]['amount']);
        $this->assertSame('TEMP Performance Item 1', $entry->document['names']['product_id'][$this->item['productId']]);
    }

    public function test_a_refused_delete_leaves_no_entry(): void
    {
        $sale = $this->sell();
        $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $sale, 'items' => [['productId' => $this->item['productId'], 'variantId' => $this->item['variantId'], 'qty' => 1, 'price' => 100]]])->assertCreated();
        $this->deleteJson("/api/pos-sales/$sale")->assertUnprocessable();

        $entry = $this->postJson('/api/inventory-entries', ['entry_date' => '2026-12-01', 'items' => [['product_id' => $this->item['productId'], 'variant_id' => $this->item['variantId'], 'quantity' => 5, 'unit_price' => 50]]])->json('data.id');
        DB::table('stocks')->update(['quantity' => 0, 'available_quantity' => 0]);
        $this->deleteJson("/api/inventory-entries/$entry")->assertUnprocessable();
        $this->assertDatabaseHas('inventory_entries', ['id' => $entry]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_purchases_and_warehouse_documents_leave_their_lines(): void
    {
        $supplier = $this->supplier();
        $line = ['product_id' => $this->item['productId'], 'variant_id' => $this->item['variantId'], 'quantity' => 5, 'rate' => 50, 'unit_price' => 50];
        foreach (['invoices' => 'purchase_invoices', 'inventory-entries' => 'inventory_entries', 'purchase-returns' => 'purchase_returns'] as $page => $table) {
            $id = $this->postJson("/api/$page", ['supplier_id' => $supplier, 'invoice_no' => "B-$page", 'invoice_date' => '2026-12-01', 'entry_date' => '2026-12-01', 'return_date' => '2026-12-01', 'items' => [$line]])->assertCreated()->json('data.id');
            $this->deleteJson("/api/$page/$id")->assertOk();
            $entry = $this->entry($table, 'deleted');
            $this->assertSame($id, $entry->record_id);
            $this->assertEquals(5, $entry->document['lines']['Items'][0]['quantity'], $table);
            $this->assertNotSame('', $entry->label, $table);
        }

        $purchase = $this->purchase();
        $this->deleteJson("/api/direct-purchases/$purchase")->assertOk();
        $entry = $this->entry('direct_purchases', 'deleted');
        $this->assertSame(['B-77', 500.0, 'Cotton shirt'], [$entry->label, $entry->amount, $entry->document['lines']['Items'][0]['product_name']]);
        $this->assertSame('Sri Textiles', $entry->document['names']['supplier_id'][$supplier]);
    }

    public function test_an_edited_purchase_shows_what_changed_and_keeps_the_old_one(): void
    {
        $purchase = $this->purchase();
        // The barcode page only moves it to the next step.
        $this->putJson("/api/direct-purchases/$purchase", ['invoiceWorkflowStatus' => 'invoice_progress'])->assertOk();
        $this->putJson("/api/direct-purchases/$purchase", [...$this->purchaseBody(), 'invoiceWorkflowStatus' => 'invoice_progress'])->assertOk();
        $this->assertDatabaseCount('audit_logs', 0);

        $this->putJson("/api/direct-purchases/$purchase", $this->purchaseBody(3, 120))->assertOk();
        $entry = $this->entry('direct_purchases', 'changed');
        $changes = $this->changes($entry);
        $this->assertSame('500.00 > 360.00', $changes['Total']);
        $this->assertSame('5 x 100.00, price 200.00, total 500.00 > 3 x 120.00, price 200.00, total 360.00', $changes['Cotton shirt 40']);
        $this->assertEquals(5, $entry->document['lines']['Items'][0]['qty']);
    }

    public function test_cancelled_dealer_invoices_and_orders_and_transfers(): void
    {
        $customer = $this->postJson('/api/customers', ['name' => 'Dealer', 'mobileNo' => '9000000001'])->assertCreated()->json('data.id');
        $line = ['productId' => $this->item['productId'], 'variantId' => $this->item['variantId'], 'qty' => 4, 'price' => 100];
        $invoice = $this->postJson('/api/dealer-invoices', ['customerId' => $customer, 'items' => [$line]])->assertCreated()->json('data.id');
        $this->deleteJson("/api/dealer-invoices/$invoice")->assertOk();
        $entry = $this->entry('dealer_invoices', 'cancelled');
        $this->assertStringEndsWith('> CANCELLED', $this->changes($entry)['Status']);
        $this->assertNotSame('CANCELLED', $entry->document['record']['status']);
        $this->assertCount(1, $entry->document['lines']['Items']);

        $order = $this->postJson('/api/customer-orders', ['customerId' => $customer, 'orderDate' => '2026-12-01', 'items' => [$line]])->assertCreated()->json('data.id');
        $this->putJson("/api/customer-orders/$order", ['customerId' => $customer, 'items' => [[...$line, 'qty' => 1]]])->assertOk();
        $this->assertSame('4 x 100.00, total 400.00 > 1 x 100.00, total 100.00', $this->changes($this->entry('customer_orders', 'changed'))['TEMP Performance Item 1']);
        $this->deleteJson("/api/customer-orders/$order")->assertOk();
        $this->assertCount(1, $this->entry('customer_orders', 'deleted')->document['lines']['Items']);

        $second = Store::create(['name' => 'Second shop', 'code' => 'CL2', 'is_active' => true]);
        $this->user->assignedStores()->sync([$this->store->id, $second->id]);
        $transfer = $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)->postJson('/api/stock-outwards', ['target_store_id' => $second->id, 'outward_date' => '2026-12-01',
            'items' => [['product_id' => $this->item['productId'], 'variant_id' => $this->item['variantId'], 'quantity' => 2]]])->assertCreated()->json('data.id');
        $this->postJson("/api/stock-outwards/$transfer/cancel")->assertOk();
        $this->assertSame($this->store->id, $this->entry('stock_outwards', 'cancelled')->store_id);
    }

    public function test_manual_vouchers_and_opening_balances(): void
    {
        $accounts = collect($this->getJson('/api/accounting/accounts')->json('data'))->keyBy('name');
        [$rent, $cash] = [$accounts['Rent']['id'], ChartOfAccounts::system($this->store->id, 'cash')];
        $body = fn (int $amount) => ['voucher_type' => 'payment', 'voucher_date' => '2026-10-31', 'narration' => 'Rent', 'lines' => [['ledger_account_id' => $rent, 'debit' => $amount], ['ledger_account_id' => $cash, 'credit' => $amount]]];
        $voucher = $this->postJson('/api/accounting/vouchers', $body(1000))->assertCreated()->json('data');
        $this->putJson("/api/accounting/vouchers/{$voucher['id']}", $body(900))->assertOk();
        $this->assertSame(['Amount' => '1000.00 > 900.00', 'Rent' => 'debit 1000.00 > debit 900.00', 'Cash in Hand' => 'credit 1000.00 > credit 900.00'], $this->changes($this->entry('vouchers', 'changed')));
        $this->deleteJson("/api/accounting/vouchers/{$voucher['id']}")->assertOk();
        $entry = $this->entry('vouchers', 'deleted');
        $this->assertSame($voucher['voucher_no'], $entry->label);
        $this->assertCount(2, $entry->document['lines']['Lines']);

        // The books write a bill's own voucher again and again; that is not a person's change.
        $this->deleteJson('/api/pos-sales/'.$this->sell())->assertOk();
        $this->assertSame(2, AuditLog::where('subject', 'vouchers')->count());

        $this->putJson("/api/accounting/accounts/$rent", ['opening_balance' => 250, 'opening_type' => 'dr'])->assertOk();
        $this->assertSame(['Opening balance' => '0.00 > 250.00'], $this->changes($this->entry('ledger_accounts', 'changed')));
        AuditLog::query()->toBase()->delete();
        $this->putJson('/api/opening-balances/ledgers', ['rows' => [['id' => $rent, 'opening_balance' => 300], ['id' => $cash, 'opening_balance' => 0]]])->assertOk();
        $this->assertSame([['Opening balance' => '250.00 > 300.00'], 'Rent'], [$this->changes($entry = $this->entry('ledger_accounts', 'changed')), $entry->label]);

        $bill = ['party_type' => 'supplier', 'party_id' => $this->supplier(), 'bill_no' => 'OLD-1', 'bill_date' => '2026-03-01', 'amount' => 900];
        $id = $this->postJson('/api/opening-balances/bills', $bill)->assertCreated()->json('data.id');
        $this->putJson("/api/opening-balances/bills/$id", [...$bill, 'amount' => 700])->assertOk();
        $this->assertSame(['Amount' => '900.00 > 700.00'], $this->changes($this->entry('opening_bills', 'changed')));
        $this->deleteJson("/api/opening-balances/bills/$id")->assertOk();
        $this->assertSame(700.0, $this->entry('opening_bills', 'deleted')->amount);
    }

    public function test_a_purchase_order_that_is_edited_and_deleted(): void
    {
        $body = fn (int $quantity) => ['supplier_id' => DB::table('suppliers')->value('id') ?? $this->supplier(), 'items' => [['product_id' => $this->item['productId'], 'variant_id' => $this->item['variantId'], 'quantity' => $quantity, 'unit_cost' => 50]]];
        $id = $this->postJson('/api/purchase-orders', $body(10))->assertCreated()->json('data.id');
        $this->putJson("/api/purchase-orders/$id", $body(10))->assertOk();
        $this->assertDatabaseCount('audit_logs', 0);
        $this->putJson("/api/purchase-orders/$id", $body(12))->assertOk();
        $this->assertSame('500.00 > 600.00', $this->changes($this->entry('purchase_orders', 'changed'))['Total amount']);
        $this->deleteJson("/api/purchase-orders/$id")->assertOk();
        $this->assertEquals(12, $this->entry('purchase_orders', 'deleted')->document['lines']['Items'][0]['quantity']);
    }

    public function test_the_price_on_printed_labels(): void
    {
        $purchase = $this->purchase();
        $line = DB::table('direct_purchase_items')->where('direct_purchase_id', $purchase)->value('id');
        foreach (['L-1', 'L-2'] as $code) {
            Barcode::create(['product_id' => $this->item['productId'], 'barcode' => $code, 'product_name' => 'Cotton shirt', 'direct_purchase_id' => $purchase, 'direct_purchase_item_id' => $line, 'mrp' => 200, 'is_active' => true]);
        }
        $this->putJson('/api/barcodes/source-item', ['directPurchaseItemId' => $line, 'mrp' => 200])->assertOk();
        $this->assertSame(0, AuditLog::where('subject', 'barcodes')->count());
        $this->putJson('/api/barcodes/source-item', ['directPurchaseItemId' => $line, 'mrp' => 150])->assertOk();
        $entry = $this->entry('barcodes', 'changed');
        $this->assertSame(['L-1 Cotton shirt and 1 more', ['MRP' => '200.00 > 150.00']], [$entry->label, $this->changes($entry)]);
    }

    public function test_a_restored_backup_brings_missing_entries_back_and_writes_over_none(): void
    {
        $this->deleteJson('/api/pos-sales/'.$this->sell())->assertOk();
        $backup = $this->postJson('/api/backups', ['backupType' => 'module', 'moduleNames' => ['settings'], 'storageMode' => 'local'])->assertCreated()->assertJsonPath('data.status', 'success')->json('data');
        $file = storage_path('app/private/'.Backup::find($backup['id'])->file_path);
        try {
            $old = DB::table('audit_logs')->first();
            DB::table('audit_logs')->update(['user_name' => 'As it is now']);
            $restore = fn () => $this->postJson("/api/backups/{$backup['id']}/restore", ['restoreType' => 'full', 'confirmNewer' => true])->assertCreated()->assertJsonPath('data.status', 'success');
            $restore();
            $this->assertSame('As it is now', AuditLog::where('uuid', $old->uuid)->value('user_name'));
            $entry = $this->entry('backup_restores', 'restored');
            $this->assertSame([$backup['file_name'], $this->user->id], [$entry->label, $entry->user_id]);

            // Its number belongs to another store's entry by now: both stay.
            $other = Store::create(['name' => 'Another shop', 'code' => 'CLX', 'is_active' => true]);
            DB::table('audit_logs')->where('uuid', $old->uuid)->update(['uuid' => (string) Str::uuid(), 'store_id' => $other->id]);
            $restore();
            $this->assertDatabaseHas('audit_logs', ['uuid' => $old->uuid, 'store_id' => $this->store->id, 'label' => $old->label]);
            $this->assertDatabaseHas('audit_logs', ['id' => $old->id, 'store_id' => $other->id]);
        } finally {
            @unlink($file);
        }
    }

    public function test_prices_tax_credit_limit_and_bank_details_show_old_and_new(): void
    {
        $product = DB::table('products')->find($this->item['productId']);
        $model = Product::find($product->id);
        $model->update(['selling_price' => 100, 'cost_price' => 70, 'description' => 'New words']);
        $this->assertDatabaseCount('audit_logs', 0);
        $model->update(['selling_price' => 80]);
        $entry = $this->entry('products', 'changed');
        $this->assertSame([['Selling price' => '100.00 > 80.00'], "$product->name ($product->code)", $this->store->id], [$this->changes($entry), $entry->label, $entry->store_id]);

        $tax = $this->postJson('/api/taxes', ['name' => 'GST 5%', 'code' => 'GST5', 'rate' => 5])->assertCreated()->json('data.id');
        Tax::find($tax)->update(['rate' => 12]);
        $this->assertSame('5.00 > 12.00', $this->changes($this->entry('taxes', 'changed'))['Rate']);

        $customer = $this->postJson('/api/customers', ['name' => 'Anbu', 'mobileNo' => '9000000002'])->json('data.id');
        Customer::find($customer)->update(['credit_limit' => 50000, 'current_balance' => 10]);
        $this->assertSame(['Credit limit' => '0.00 > 50000.00'], $this->changes($this->entry('customers', 'changed')));

        $supplier = $this->supplier(['bank_account_name' => 'Sri Textiles', 'account_no' => '111122223333', 'ifsc' => 'SBIN0000001']);
        $this->putJson("/api/suppliers/$supplier", ['name' => 'Sri Textiles', 'account_no' => '999988887777', 'remarks' => 'Same day'])->assertOk();
        $this->assertSame(['Account number' => 'ends with 3333 > ends with 7777'], $this->changes($this->entry('suppliers', 'changed')));
        $this->deleteJson("/api/suppliers/$supplier")->assertOk();
        $this->assertSame('ends with 7777', $this->entry('suppliers', 'deleted')->document['record']['Account number']);
    }

    public function test_bank_account_numbers_are_written_with_their_last_four_characters(): void
    {
        $customer = $this->postJson('/api/customers', ['name' => 'Anbu', 'mobileNo' => '9000000002'])->json('data.id');
        Customer::find($customer)->update(['account_no_ifsc' => '111122223333 / SBIN0000001']);
        $this->assertSame('- > ends with 3333, IFSC SBIN0000001', $this->changes($this->entry('customers', 'changed'))['Account number and IFSC']);
        $agent = Agent::create(['store_id' => $this->store->id, 'name' => 'Ravi', 'code' => 'AG-1', 'account_no' => '111122223333', 'is_active' => true]);
        $agent->update(['account_no' => '444455556666']);
        $this->assertSame('ends with 3333 > ends with 6666', $this->changes($this->entry('agents', 'changed'))['Account number']);
        $this->store->fresh()->update(['account_no' => '777788889999']);
        $this->assertSame('- > ends with 9999', $this->changes($this->entry('stores', 'changed'))['Account number']);

        $written = DB::table('audit_logs')->get()->toJson();
        foreach (['11112222', '44445555', '77778888'] as $start) {
            $this->assertStringNotContainsString($start, $written);
        }
    }

    /** Redeeming looks a voucher up by its number, so the log must not hand it out. */
    public function test_a_gift_voucher_number_is_written_with_its_last_four_characters(): void
    {
        $gift = fn (string $number, string $kind) => GiftCredit::create(['store_id' => $this->store->id, 'kind' => $kind, 'number' => $number, 'issued_on' => now()->toDateString(),
            'original_amount' => 500, 'balance' => 500, 'status' => 'ACTIVE']);
        $gift('GVC-SHOP-20261226-4321', GiftCredit::GIFT_VOUCHER)->forceFill(['status' => 'CANCELLED'])->save();
        $cancelled = $this->entry('gift_credits', 'cancelled');
        $this->assertSame(['ends with 4321', 'ends with 4321', 500.0], [$cancelled->label, $cancelled->document['record']['number'], $cancelled->amount]);
        $gift('CRN-SHOP-20261226-8765', GiftCredit::CREDIT_NOTE)->delete();
        $this->assertSame('ends with 8765', $this->entry('gift_credits', 'deleted')->label);

        // A number with a secret code is written without it.
        $gift('GVC-SHOP-20261226-0005-K7M9QX', GiftCredit::GIFT_VOUCHER)->delete();
        $this->assertSame('GVC-SHOP-20261226-0005', DB::table('audit_logs')->where('subject', 'gift_credits')->orderByDesc('id')->value('label'));
        $this->assertStringNotContainsString('K7M9QX', DB::table('audit_logs')->get()->toJson());
        DB::table('audit_logs')->where('label', 'GVC-SHOP-20261226-0005')->delete();

        // Cancelling a bill gives the voucher its money back, and the bill's copy names the voucher it was paid with.
        $gift('GVC-SHOP-20261226-9876', GiftCredit::GIFT_VOUCHER);
        $sale = $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 0,
            'vouchers' => [['number' => 'GVC-SHOP-20261226-9876', 'amount' => 100]], 'items' => [[...$this->item, 'qty' => 1]]])->assertCreated()->json('data.id');
        $this->deleteJson("/api/pos-sales/$sale")->assertOk();
        $this->assertSame('ends with 9876', collect($this->entry('pos_sales', 'deleted')->document['lines']['Payments'])->firstWhere('payment_mode', 'GIFT_VOUCHER')['reference_no']);
        $this->assertStringNotContainsString('-SHOP-20261226-', DB::table('audit_logs')->get()->toJson());
    }

    public function test_a_used_product_is_shown_as_switched_off(): void
    {
        $this->sell();
        $this->deleteJson('/api/products/'.$this->item['productId'])->assertOk();
        $this->assertSame(['Active' => 'Yes > No'], $this->changes($this->entry('products', 'switched_off')));
    }

    public function test_logins_and_rights_are_followed_but_never_a_password(): void
    {
        $body = ['name' => 'Kavi', 'username' => 'kavi', 'email' => 'kavi@example.test', 'password' => 'first-secret-1', 'role' => 'cashier', 'store_id' => $this->store->id, 'companyIds' => [$this->store->id],
            'pagePermissions' => ['/sales/pos-sales' => ['view' => true, 'add' => true, 'edit' => false, 'delete' => false]]];
        $id = $this->postJson('/api/user-access', $body)->assertCreated()->json('data.id');
        $this->assertSame('- > cashier', $this->changes($this->entry('users', 'added'))['Role']);

        $this->putJson("/api/user-access/$id", [...$body, 'role' => 'manager', 'password' => 'second-secret-2',
            'pagePermissions' => ['/sales/pos-sales' => ['view' => true, 'add' => true, 'edit' => false, 'delete' => true]]])->assertOk();
        $changes = $this->changes($this->entry('users', 'changed'));
        $this->assertSame('cashier > manager', $changes['Role']);
        $this->assertSame('- > changed', $changes['Password']);
        $this->assertSame('view, add > view, add, delete', $changes['Page rights: /sales/pos-sales']);

        $all = DB::table('audit_logs')->get()->toJson();
        $second = Store::create(['name' => 'Second shop', 'code' => 'CL2', 'is_active' => true]);
        $this->user->assignedStores()->sync([$this->store->id, $second->id]);
        AuditLog::query()->toBase()->delete();
        $here = $this->withHeader('X-Company-Scope-Id', (string) $this->store->id);
        $here->putJson("/api/user-access/$id", ['companyIds' => [$this->store->id, $second->id]])->assertOk();
        $this->assertSame(['Stores' => 'TEMP POS Performance > Second shop, TEMP POS Performance'], $this->changes($this->entry('users', 'changed')));

        $this->deleteJson("/api/user-access/$id")->assertOk();
        $this->entry('users', 'deleted');
        $all .= DB::table('audit_logs')->get()->toJson();
        foreach (['first-secret-1', 'second-secret-2', '$2y$', '$argon'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_approval_limits(): void
    {
        $limits = fn (int $percent) => ['enabled' => true, 'limits' => [['role' => 'cashier', 'max_discount_percent' => $percent, 'max_refund_amount' => 0, 'max_credit_amount' => 0, 'allow_no_receipt_refund' => false]]];
        $this->putJson('/api/approvals/limits', $limits(5))->assertOk();
        AuditLog::query()->toBase()->delete();
        $this->putJson('/api/approvals/limits', $limits(5))->assertOk();
        $this->assertDatabaseCount('audit_logs', 0);
        $this->putJson('/api/approvals/limits', $limits(40))->assertOk();
        $changes = $this->changes($this->entry('approval_limits', 'changed'));
        $this->assertSame(['Cashier'], array_keys($changes));
        $this->assertStringContainsString('discount up to 40%', $changes['Cashier']);
    }

    public function test_work_the_app_does_by_itself_is_marked_as_the_system(): void
    {
        auth()->forgetGuards();
        Customer::create(['name' => 'Imported', 'phone' => '9', 'store_id' => $this->store->id])->update(['credit_limit' => 10]);
        $entry = $this->entry('customers', 'changed');
        $this->assertSame(['system', null, null], [$entry->source, $entry->user_id, $entry->user_name]);
    }

    public function test_a_bill_cancelled_on_the_other_server_is_marked(): void
    {
        $sale = $this->sell();
        auth()->forgetGuards();
        StoreLocalNode::create(['store_id' => $this->store->id, 'tenant_key' => 'tenant-abc', 'sync_token' => 'token-xyz', 'enabled' => true]);
        $this->withHeaders(['X-Sync-Replay' => '1', 'X-Company-Scope-Id' => (string) $this->store->id, 'X-Tenant-Key' => 'tenant-abc', 'X-Sync-Token' => 'token-xyz'])
            ->deleteJson("/api/pos-sales/$sale")->assertOk();
        $this->assertSame('sync', $this->entry('pos_sales', 'deleted')->source);
    }

    public function test_the_page_lists_filters_and_opens_an_entry(): void
    {
        $this->deleteJson('/api/pos-sales/'.$this->sell())->assertOk();
        Product::find($this->item['productId'])->update(['selling_price' => 80]);
        $list = fn (array $filter = []) => $this->getJson('/api/v1/change-log?'.http_build_query(['page' => 1, ...$filter]))->assertOk();

        $rows = $list()->assertJsonPath('pagination.total', 2)->json('data');
        $this->assertSame(['Product', 'POS bill'], array_column($rows, 'subject_name'));
        $this->assertSame([false, true], array_column($rows, 'has_document'));
        $this->assertArrayNotHasKey('document', $rows[1]);
        $this->assertSame($this->store->name, $rows[1]['store_name']);
        $today = now(config('app.business_timezone'))->toDateString();
        foreach ([[['subject' => 'products'], 1], [['action' => 'deleted'], 1], [['action' => 'cancelled'], 0], [['search' => 'TEMP-PERF-0001'], 1], [['search' => '%'], 0], [['from' => $today, 'to' => $today], 2],
            [['to' => '2026-01-01'], 0], [['user_id' => $this->user->id], 2]] as [$filter, $count]) {
            $this->assertCount($count, $list($filter)->json('data'), json_encode($filter));
        }
        $this->getJson('/api/v1/change-log?subject=password_reset_tokens')->assertUnprocessable();
        $this->getJson('/api/v1/change-log?column_filters=nonsense')->assertUnprocessable();

        // The filter panel of the table: [column, how, text, rows found].
        foreach ([['action', 'contains', 'delet', 1], ['subject', 'equal', 'pos bill', 1], ['subject', 'not_equal', 'POS bill', 1], ['subject', 'begins_with', 'bill', 0], ['source', 'contains', 'web', 2],
            ['source', 'ends_with', 'server', 0], ['label', 'ends_with', 'item 1 (TEMP-PERF-0001)', 1], ['label', 'not_contains', 'item', 1], ['changes', 'contains', 'Selling price', 1],
            ['changes', 'not_contains', 'Selling price', 1], ['changes', 'blank', '', 1], ['amount', 'equal', '200', 1], ['amount', 'not_blank', '', 1], ['user_name', 'contains', '', 2], ['at', 'contains', 'x', 2]] as [$field, $operator, $value, $count]) {
            $this->assertCount($count, $list(['column_filters' => json_encode([compact('field', 'operator', 'value')])])->json('data'), "$field $operator $value");
        }
        $this->assertCount(1, $list(['search' => '80.00'])->json('data'));
        $this->assertCount(0, $list(['search' => '80.00', 'field' => 'label'])->json('data'));
        $this->assertCount(1, $list(['search' => 'changed', 'field' => 'action'])->json('data'));

        // Group By: how many of each, by the name the page shows, and the rows of one group.
        $groups = $list(['group_summary' => 1, 'group_by' => 'subject'])->json('data');
        $this->assertEqualsCanonicalizing([['pos_sales', 'POS bill', 1], ['products', 'Product', 1]], array_map(array_values(...), $groups));
        $this->assertSame([$rows[1]['id']], array_column($list(['column_filters' => json_encode([['field' => 'subject', 'operator' => 'equals', 'value' => 'pos_sales']])])->json('data'), 'id'));

        // An export reads the whole list in batches.
        $this->getJson('/api/v1/change-log?all=true&batch=1&action=deleted')->assertOk()->assertJsonPath('data.0.id', $rows[1]['id'])->assertJsonPath('next_before_id', null)->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/change-log/'.$rows[1]['id'])->assertOk()->assertJsonPath('data.document.lines.Payments.0.payment_mode', 'CASH');
        $options = $this->getJson('/api/v1/change-log/options')->assertOk()->json('data');
        $this->assertSame([['value' => $this->user->id, 'label' => $this->user->name]], $options['users']);
    }

    public function test_only_administrators_of_the_store_see_it_and_nobody_changes_it(): void
    {
        $this->deleteJson('/api/pos-sales/'.$this->sell())->assertOk();
        $id = AuditLog::value('id');

        $other = Store::create(['name' => 'Another shop', 'code' => 'CLX', 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['username' => 'other-admin', 'role' => 'admin', 'store_id' => $other->id]));
        $this->assertSame([], $this->getJson('/api/v1/change-log?subject=pos_sales')->assertOk()->json('data'));
        $this->getJson("/api/v1/change-log/$id")->assertNotFound();
        foreach (['cashier', 'supervisor', 'manager'] as $role) {
            Sanctum::actingAs(User::factory()->create(['username' => "cl-$role", 'role' => $role, 'store_id' => $this->store->id]));
            $this->getJson('/api/v1/change-log')->assertForbidden();
            $this->getJson("/api/v1/change-log/$id")->assertForbidden();
        }

        $methods = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'change-log'))->flatMap(fn ($route) => $route->methods())->unique()->values()->all();
        $this->assertSame(['GET', 'HEAD'], $methods);
        $entry = AuditLog::withoutGlobalScopes()->findOrFail($id);
        $entry->forceFill(['user_name' => 'Somebody else'])->save();
        $entry->delete();
        $this->assertDatabaseHas('audit_logs', ['id' => $id, 'user_name' => $this->user->name]);
    }

    public function test_every_followed_record_has_a_name_and_real_columns(): void
    {
        $this->assertSame(count(ChangeLog::DOCUMENTS) + count(ChangeLog::MASTERS) + count(ChangeLog::OTHERS), count(ChangeLog::subjects()));
        $columns = fn (string $table) => Schema::getColumnListing($table);
        foreach (ChangeLog::DOCUMENTS as $table => $about) {
            $this->assertSame([], array_diff(array_filter([$about[1], $about[2]]), $columns($table)), $table);
            foreach ($about[3] as [$child, $column]) {
                $this->assertContains($column, $columns($child), $child);
            }
        }
        foreach (ChangeLog::MASTERS as $table => [, $fields]) {
            $this->assertSame([], array_diff(array_map(fn ($field) => explode('.', $field)[0], array_keys($fields)), $columns($table)), $table);
        }
    }

    public function test_an_employees_pay_and_bank_account_leave_an_entry_with_the_last_four_digits(): void
    {
        $employee = Employee::create(['store_id' => $this->store->id, 'name' => 'Asha', 'code' => 'E77', 'salary' => 12000, 'is_active' => true]);
        $employee->forceFill(['master_details' => ['bank_account_no' => '111122223333', 'bank_ifsc' => 'SBIN0000001']])->save();
        AuditLog::query()->delete();

        $this->putJson("/api/employees/$employee->id", ['name' => 'Asha', 'code' => 'E77', 'salary' => 15000, 'bank_account_no' => '999988887777', 'bank_ifsc' => 'HDFC0000002'])->assertOk();

        $entry = $this->entry('employees', 'changed');
        $changes = $this->changes($entry);
        $this->assertSame('12000.00 > 15000.00', str_replace(',', '', $changes['Salary']));
        $this->assertSame('ends with 3333 > ends with 7777', $changes['Account number']);
        $this->assertSame('SBIN0000001 > HDFC0000002', $changes['IFSC']);
        $this->assertStringNotContainsString('99998888', DB::table('audit_logs')->get()->toJson());
    }

    public function test_a_new_messaging_key_is_noted_without_the_key(): void
    {
        $this->user->update(['role' => 'admin']);
        AuditLog::query()->delete();
        $this->putJson('/api/messaging-settings/sms', ['enabled' => false, 'auth_key' => 'TEST-ONLY-KEY-1'])->assertOk();

        $this->assertSame(['Key' => '- > changed'], $this->changes($this->entry('messaging_keys', 'changed')));
        $this->assertStringNotContainsString('TEST-ONLY-KEY', DB::table('audit_logs')->get()->toJson());
    }
}
