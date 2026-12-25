<?php

namespace Tests\Feature\Sales;

use App\Models\Barcode;
use App\Models\Customer;
use App\Models\PosReturn;
use App\Models\PosReturnItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** What a return pays back, what the goods are worth when they come back, and what the customer owes afterwards. */
class PosReturnMoneyTest extends TestCase
{
    use RefreshDatabase;

    private int $store;

    private array $medium;

    private array $large;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(1);
        $this->store = $fixture['store']->id;
        Sanctum::actingAs($fixture['user']);
        // One shirt in two sizes: M at 200, L at 300, both bought at 150.
        $this->medium = [...$fixture['items'][0], 'price' => 200, 'tax' => 5, 'cost' => 150];
        $variant = ProductVariant::create(['product_id' => $this->medium['productId'], 'sku' => 'SHIRT-L', 'barcode' => 'SHIRT-L', 'cost_price' => 150, 'selling_price' => 300, 'mrp' => 300]);
        $variant->forceFill(['store_id' => $this->store])->saveQuietly();
        $label = Barcode::create(['product_id' => $this->medium['productId'], 'variant_id' => $variant->id, 'barcode' => 'SHIRT-L', 'product_name' => 'Shirt', 'selling_price' => 300, 'mrp' => 300, 'is_active' => true]);
        Stock::create(['store_id' => $this->store, 'product_id' => $this->medium['productId'], 'variant_id' => $variant->id, 'quantity' => 10, 'available_quantity' => 10]);
        $this->large = ['productId' => $this->medium['productId'], 'variantId' => $variant->id, 'barcodeId' => $label->id, 'qty' => 1, 'price' => 300, 'tax' => 5, 'cost' => 150];
    }

    private function sell(array $items, array $extra = []): array
    {
        return $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => 5000, 'items' => $items, ...$extra])
            ->assertCreated()->json('data');
    }

    private function giveBack(int $saleId, array $item, array $extra = [])
    {
        return $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $saleId, 'items' => [array_diff_key($item, ['price' => 0, 'tax' => 0, 'cost' => 0])], ...$extra]);
    }

    private function customer(): Customer
    {
        $customer = Customer::create(['name' => 'Credit customer', 'code' => 'CR-1', 'phone' => '9000000001', 'is_active' => true]);
        $customer->forceFill(['store_id' => $this->store])->saveQuietly();

        return $customer;
    }

    private function onCredit(Customer $customer, float $paidNow = 0): array
    {
        return $this->sell([$this->medium], ['saleSaveAs' => null, 'isCredit' => true, 'customerId' => $customer->id, 'cashAmount' => $paidNow]);
    }

    private function assertOwes(float $amount, Customer $customer): void
    {
        $this->assertEqualsWithDelta($amount, (float) $customer->fresh()->current_balance, 0.001, 'the balance on the screen');
        $ledger = DB::table('credit_ledgers')->where('customer_id', $customer->id)->selectRaw('COALESCE(SUM(debit - credit), 0) as owed')->value('owed');
        $this->assertEqualsWithDelta($amount, (float) $ledger, 0.001, 'the credit ledger');
        $books = DB::table('voucher_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('a.party_type', 'customer')->where('a.party_id', $customer->id)->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as owed')->value('owed');
        $this->assertEqualsWithDelta($amount, (float) $books, 0.001, 'the customer in the books');
    }

    public function test_each_size_is_refunded_at_its_own_price(): void
    {
        $sale = $this->sell([$this->medium, $this->large]);
        $this->assertSame('525.00', $sale['grand_total']);

        $this->giveBack($sale['id'], $this->large)->assertCreated()->assertJsonPath('data.total_refund', '315.00')
            ->assertJsonPath('data.items.0.tax_amount', '15.00')->assertJsonPath('data.items.0.pos_sale_item_id', $sale['items'][1]['id']);
        // The bill, loaded again, has only the M left on it.
        $lines = $this->getJson('/api/pos-returns/source-bill?billNo='.$sale['bill_no'])->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.variantId', $this->medium['variantId'])->assertJsonPath('data.items.0.refundLeft', 210)->json('data.items');
        $this->giveBack($sale['id'], $this->large)->assertUnprocessable();
        $this->giveBack($sale['id'], $lines[0])->assertCreated()->assertJsonPath('data.total_refund', '210.00');
        $this->assertEqualsWithDelta(525.0, (float) PosReturn::sum('total_refund'), 0.001);
    }

    public function test_a_size_that_is_not_named_is_asked_for_instead_of_guessed(): void
    {
        $sale = $this->sell([$this->medium, $this->large]);
        $this->giveBack($sale['id'], ['productId' => $this->medium['productId'], 'qty' => 1])->assertUnprocessable()
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'more than one size or price'));

        $single = $this->sell([$this->large]);
        $this->giveBack($single['id'], ['productId' => $this->medium['productId'], 'qty' => 1])->assertCreated()->assertJsonPath('data.total_refund', '315.00');
        $this->assertEquals(9, Stock::where('variant_id', $this->large['variantId'])->value('quantity')); // Back to its own size: 10 less one sold.
    }

    public function test_the_same_item_at_two_prices_is_refunded_by_its_line_and_never_above_it(): void
    {
        $sale = $this->sell([[...$this->medium, 'qty' => 3, 'discount' => 100], $this->medium]);
        [$cheap, $full] = array_column($sale['items'], 'id');
        $this->giveBack($sale['id'], [...$this->medium, 'saleItemId' => $full])->assertCreated()->assertJsonPath('data.total_refund', '210.00');
        $this->giveBack($sale['id'], [...$this->medium, 'saleItemId' => $full])->assertUnprocessable();
        foreach ([1, 1, 1] as $qty) {
            $this->giveBack($sale['id'], [...$this->medium, 'saleItemId' => $cheap, 'qty' => $qty])->assertCreated();
        }
        $this->assertEqualsWithDelta((float) $sale['grand_total'], (float) PosReturn::sum('total_refund'), 0.001);
    }

    public function test_a_return_saved_at_the_average_before_never_makes_the_bill_pay_back_more_than_it_came_to(): void
    {
        $sale = $this->sell([$this->medium, $this->large]);
        $old = PosReturn::create(['store_id' => $this->store, 'pos_sale_id' => $sale['id'], 'return_no' => 'RET-OLD-1', 'return_date' => now(), 'total_refund' => 262.5, 'refund_mode' => 'CASH', 'status' => 'COMPLETED']);
        PosReturnItem::create(['pos_return_id' => $old->id, 'product_id' => $this->medium['productId'], 'variant_id' => $this->medium['variantId'], 'quantity' => 1,
            'refund_price' => 200, 'tax_rate' => 5, 'tax_amount' => 12.5, 'subtotal' => 262.5]);

        $this->giveBack($sale['id'], $this->medium)->assertUnprocessable();
        $this->giveBack($sale['id'], $this->large)->assertCreated()->assertJsonPath('data.total_refund', '262.50');
        $this->assertSame('262.50', $old->fresh()->total_refund);
    }

    public function test_goods_come_back_at_what_they_cost_when_they_were_sold(): void
    {
        $sale = $this->sell([$this->medium]);
        Product::withoutGlobalScopes()->whereKey($this->medium['productId'])->update(['cost_price' => 175]); // The cost of the next purchase.
        $return = $this->giveBack($sale['id'], $this->medium)->assertCreated()->assertJsonPath('data.items.0.cost_price', '150.00')->json('data');
        $this->assertEquals(150, DB::table('stock_batches')->where('reference_type', 'POS_RETURN')->where('reference_id', $return['id'])->value('cost_price'));
        $this->assertEquals(150, DB::table('stock_transactions')->where('reference_type', 'POS_RETURN')->where('reference_id', $return['id'])->value('cost_price'));

        // Without a bill: what the product costs now, whatever the screen sends.
        $return = $this->postJson('/api/pos-returns', ['standalone' => true, 'items' => [['cost' => 9] + $this->medium]])->assertCreated()->json('data');
        $this->assertEquals(175, DB::table('stock_batches')->where('reference_type', 'POS_RETURN')->where('reference_id', $return['id'])->value('cost_price'));
    }

    public function test_a_cancelled_bill_puts_goods_without_a_batch_back_at_their_cost(): void
    {
        $sale = $this->sell([$this->large]); // This size has stock but no batch, as goods from before batches do.
        $this->deleteJson('/api/pos-sales/'.$sale['id'])->assertOk();
        $this->assertEquals(150, DB::table('stock_batches')->where('variant_id', $this->large['variantId'])->value('cost_price'));
    }

    public function test_cancelling_a_collected_credit_bill_leaves_the_other_bill_owed(): void
    {
        $customer = $this->customer();
        [$collected, $open] = [$this->onCredit($customer), $this->onCredit($customer)];
        $this->assertOwes(420, $customer);
        $this->postJson('/api/settlements', ['action' => 'settle', 'billIds' => [$collected['id']], 'cashAmount' => 210])->assertCreated();
        $this->assertOwes(210, $customer);

        $this->deleteJson('/api/pos-sales/'.$collected['id'])->assertOk();
        $this->assertOwes(210, $customer);
        $this->deleteJson('/api/pos-sales/'.$open['id'])->assertOk();
        $this->assertOwes(0, $customer);
    }

    public function test_cancelling_a_part_paid_credit_bill_takes_off_only_what_was_owed(): void
    {
        $customer = $this->customer();
        $sale = $this->onCredit($customer, 100);
        $this->assertOwes(110, $customer);
        $this->deleteJson('/api/pos-sales/'.$sale['id'])->assertOk();
        $this->assertOwes(0, $customer);
    }

    public function test_a_return_of_an_unpaid_credit_bill_comes_off_what_the_customer_owes(): void
    {
        $customer = $this->customer();
        $sale = $this->onCredit($customer);
        $this->getJson('/api/pos-returns/source-bill?billNo='.$sale['bill_no'])->assertOk()->assertJsonPath('data.dueAmount', 210);

        $return = $this->giveBack($sale['id'], $this->medium, ['refundMode' => 'CASH'])->assertCreated()
            ->assertJsonPath('data.total_refund', '210.00')->assertJsonPath('data.due_adjusted', '210.00')->assertJsonPath('data.refund_mode', 'DUE')->json('data');
        $this->assertOwes(0, $customer);
        $this->getJson('/api/settlements/unpaid-bills?status=open&all=true')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/pos-returns/credit-return?returnNo=RR/'.$return['id'])->assertUnprocessable();
        $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'items' => [$this->medium], 'appliedPosReturnId' => $return['id']])->assertUnprocessable();
    }

    public function test_only_the_part_already_paid_is_paid_back(): void
    {
        $customer = $this->customer();
        $sale = $this->sell([[...$this->medium, 'qty' => 2]], ['saleSaveAs' => null, 'isCredit' => true, 'customerId' => $customer->id, 'cashAmount' => 100]);
        $this->assertOwes(320, $customer);
        $this->giveBack($sale['id'], $this->medium)->assertCreated()->assertJsonPath('data.due_adjusted', '210.00');
        $this->assertOwes(110, $customer);

        $this->giveBack($sale['id'], $this->medium, ['refundMode' => 'CREDIT_NOTE'])->assertCreated()->assertJsonPath('data.due_adjusted', '110.00')
            ->assertJsonPath('data.refund_mode', 'CREDIT_NOTE')->assertJsonPath('data.credit_note.amount', 100);
        $this->assertOwes(0, $customer);
        $this->assertEqualsWithDelta(100.0, (float) DB::table('voucher_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('a.system_key', 'cash')->sum(DB::raw('l.debit - l.credit')), 0.001, 'the cash taken with the bill stays in the till');
    }

    public function test_a_bill_nobody_paid_yet_pays_nothing_back_and_a_paid_bill_pays_everything_back(): void
    {
        $open = $this->sell([$this->medium], ['saleSaveAs' => 'unsettled', 'cashAmount' => 0]);
        $this->giveBack($open['id'], $this->medium)->assertCreated()->assertJsonPath('data.due_adjusted', '210.00');
        $this->assertSame('SETTLED', DB::table('pos_sales')->where('id', $open['id'])->value('status'));

        $paid = $this->sell([$this->medium], ['cashAmount' => 210]);
        $this->giveBack($paid['id'], $this->medium)->assertCreated()->assertJsonPath('data.due_adjusted', '0.00')->assertJsonPath('data.refund_mode', 'CASH');
    }

    public function test_a_one_piece_label_with_another_quantity_says_what_to_change(): void
    {
        Product::withoutGlobalScopes()->whereKey($this->medium['productId'])->update(['selling_mode' => 'PIECE']);
        $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'cashAmount' => 500, 'items' => [[...$this->medium, 'qty' => 2]]])->assertUnprocessable()
            ->assertJsonPath('errors', fn ($errors) => $errors['items.0.barcodeId'][0] === 'One label is one piece. Set the quantity to 1.');
    }

    /** The label that goes back on the shelf is the one the bill sold, whatever the screen sends. */
    public function test_a_return_never_puts_another_label_back_on_sale(): void
    {
        $sale = $this->sell([$this->medium])['id'];
        $line = DB::table('pos_sale_items')->where('pos_sale_id', $sale)->value('id');
        $active = fn (array $item) => (bool) DB::table('barcodes')->where('id', $item['barcodeId'])->value('is_active');
        Barcode::whereKey([$this->medium['barcodeId'], $this->large['barcodeId']])->update(['is_active' => false]);

        $this->giveBack($sale, [...$this->medium, 'saleItemId' => $line, 'barcodeId' => $this->large['barcodeId']])->assertCreated();

        $this->assertSame([true, false], [$active($this->medium), $active($this->large)]);
        $this->assertSame($this->medium['barcodeId'], (int) DB::table('pos_return_items')->value('barcode_id'));
    }

    public function test_an_older_bill_without_a_label_takes_back_only_a_label_of_the_same_size(): void
    {
        $active = fn (array $item) => (bool) DB::table('barcodes')->where('id', $item['barcodeId'])->value('is_active');
        foreach ([[$this->large, false], [$this->medium, true]] as [$sent, $back]) {
            $sale = $this->sell([$this->medium])['id'];
            DB::table('pos_sale_items')->where('pos_sale_id', $sale)->update(['barcode_id' => null]);
            $line = DB::table('pos_sale_items')->where('pos_sale_id', $sale)->value('id');
            Barcode::whereKey([$this->medium['barcodeId'], $this->large['barcodeId']])->update(['is_active' => false]);

            $this->giveBack($sale, [...$this->medium, 'saleItemId' => $line, 'barcodeId' => $sent['barcodeId']])->assertCreated();

            $this->assertSame($back, $active($sent));
            $this->assertSame($back ? $sent['barcodeId'] : null, DB::table('pos_return_items')->latest('id')->value('barcode_id'));
            Barcode::whereKey($this->medium['barcodeId'])->update(['is_active' => true]);
        }
    }
}
