<?php

namespace Tests\Feature\Sales;

use App\Models\Barcode;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SystemConfiguration;
use App\Models\Tax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** What a dealer owes follows returns and receipts as the ledger does, and dealer papers carry the tax and the details. */
class DealerCreditTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private Customer $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($this->fixture['user']);
        $city = SystemConfiguration::create(['store_id' => $this->fixture['store']->id, 'group' => 'city', 'key' => 'city', 'value' => 'Erode', 'is_active' => true]);
        $this->dealer = Customer::create(['store_id' => $this->fixture['store']->id, 'code' => 'DEALER-1', 'name' => 'Dealer One',
            'phone' => '9876543210', 'address' => '4 Bazaar Street', 'city' => (string) $city->id, 'pincode' => '638001', 'gstin' => '33ABCDE1234F1Z5']);
    }

    private function document(string $url, int $qty, array $extra = [], array $line = ['tax' => 0]): array
    {
        return $this->postJson("/api/$url", ['customerId' => $this->dealer->id, 'addlDiscount' => 0, 'addlCharge' => 0, 'taxLines' => [],
            'items' => [['barcodeId' => $this->fixture['items'][0]['barcodeId'], 'qty' => $qty, 'price' => 100, 'discount' => 0, ...$line]], ...$extra])->assertCreated()->json('data');
    }

    private function ledger(): float
    {
        return round((float) DB::table('voucher_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('a.name', 'Dealer One')->selectRaw('SUM(l.debit) - SUM(l.credit) as due')->value('due'), 2);
    }

    /** What the Dealer Receipt screen says the dealer owes, less what the store owes the dealer. */
    private function screen(): float
    {
        $row = collect($this->getJson('/api/dealer-receipts/dealers?with_credit=1')->assertOk()->json('data'))->firstWhere('customer_id', $this->dealer->id);

        return round(($row['due'] ?? 0) - ($row['credit'] ?? 0), 2);
    }

    public function test_the_return_of_a_paid_invoice_and_a_return_without_an_invoice_lower_what_the_dealer_owes(): void
    {
        $open = $this->document('dealer-invoices', 10);
        $paid = $this->document('dealer-invoices', 2, ['payments' => [['mode' => 'CASH', 'amount' => 200]]]);
        $this->document('dealer-invoice-returns', 2, ['dealerInvoiceId' => $paid['id']]);
        $this->assertSame(800.0, $this->ledger());
        $this->assertSame($this->ledger(), $this->screen());

        $this->document('dealer-invoice-returns', 1);
        $this->assertSame(700.0, $this->ledger());
        $this->assertSame($this->ledger(), $this->screen());
        $this->getJson("/api/dealer-receipts/open-invoices?customer_id={$this->dealer->id}")->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $open['id'])->assertJsonPath('data.0.credit_used', 300)->assertJsonPath('data.0.balance', 700);
        $this->getJson('/api/dealer-invoices')->assertJsonPath('data.1.balance', 700)->assertJsonPath('data.1.payment_status', 'Part paid')->assertJsonPath('data.0.balance', 0);
        $this->assertSame(700.0, (float) $this->getJson('/api/finance/dashboard')->json('data.dealer_outstanding.total_due'));

        // No more than what is really owed can be received, and paying it closes the invoice.
        $this->postJson('/api/dealer-receipts', ['customer_id' => $this->dealer->id, 'amount' => 800, 'mode' => 'CASH'])->assertUnprocessable();
        $this->postJson('/api/dealer-receipts', ['customer_id' => $this->dealer->id, 'amount' => 700, 'mode' => 'CASH'])->assertCreated();
        $this->assertSame([0.0, 0.0], [$this->ledger(), $this->screen()]);
        $this->getJson('/api/dealer-receipts/dealers')->assertJsonCount(0, 'data');
    }

    public function test_credit_that_is_left_shows_and_is_taken_off_the_next_invoice(): void
    {
        $this->document('dealer-invoice-returns', 3);
        $this->getJson('/api/dealer-receipts/dealers')->assertJsonCount(0, 'data');
        $this->getJson('/api/dealer-receipts/dealers?with_credit=1')->assertJsonPath('data.0.credit', 300)->assertJsonPath('data.0.due', 0);
        $this->assertSame([-300.0, -300.0], [$this->ledger(), $this->screen()]);

        $next = $this->document('dealer-invoices', 5);
        $this->assertEquals([300, 200], [$next['credit_used'], $next['balance']]);
        $this->assertSame([200.0, 200.0], [$this->ledger(), $this->screen()]);
    }

    public function test_an_invoice_with_a_receipt_is_cancelled_only_after_the_receipt(): void
    {
        $invoice = $this->document('dealer-invoices', 5);
        $receipt = $this->postJson('/api/dealer-receipts', ['customer_id' => $this->dealer->id, 'amount' => 400, 'mode' => 'CASH'])->assertCreated()->json('data');

        $message = $this->deleteJson("/api/dealer-invoices/{$invoice['id']}")->assertUnprocessable()->json('message');
        $this->assertStringContainsString('₹400.00 was received on this invoice ('.$receipt['bill_no'].')', $message);
        $this->assertDatabaseHas('dealer_invoices', ['id' => $invoice['id'], 'status' => 'COMPLETED']);

        $this->deleteJson("/api/dealer-receipts/{$receipt['id']}")->assertOk();
        $this->deleteJson("/api/dealer-invoices/{$invoice['id']}")->assertOk();
        $this->assertSame([0.0, 0.0], [$this->ledger(), $this->screen()]);
    }

    public function test_a_receipt_left_on_an_invoice_cancelled_earlier_counts_as_the_dealers_credit(): void
    {
        $invoice = $this->document('dealer-invoices', 5);
        $this->postJson('/api/dealer-receipts', ['customer_id' => $this->dealer->id, 'amount' => 400, 'mode' => 'CASH'])->assertCreated();
        DB::table('dealer_invoices')->where('id', $invoice['id'])->update(['status' => 'CANCELLED']); // as it could be before the check above

        $this->assertSame(-400.0, $this->screen());
    }

    public function test_a_line_without_a_tax_is_billed_at_the_products_sales_tax_and_a_sent_rate_stays(): void
    {
        $tax = Tax::create(['store_id' => $this->fixture['store']->id, 'name' => 'GST 5%', 'code' => 'TEMP5', 'rate' => 5, 'type' => 'GST']);
        Product::whereKey($this->fixture['items'][0]['productId'])->update(['sales_tax_id' => $tax->id]);

        $this->assertEquals(5.0, $this->document('dealer-invoices', 1, [], [])['tax_amount']);
        $this->assertEquals(5.0, $this->document('dealer-invoices', 1, [], ['tax' => null])['tax_amount']);
        $this->assertEquals(0.0, $this->document('dealer-invoices', 1, [], ['tax' => 0])['tax_amount']);
        $this->assertEquals(12.0, $this->document('dealer-invoices', 1, [], ['tax' => 12])['tax_amount']);
        $this->assertEquals(5.0, $this->document('dealer-invoice-returns', 1, [], [])['tax_amount']);
    }

    public function test_the_papers_carry_the_label_details_the_dealer_and_the_invoice_a_return_is_against(): void
    {
        $item = $this->fixture['items'][0];
        Product::whereKey($item['productId'])->update(['brand_id' => Brand::forceCreate(['store_id' => $this->fixture['store']->id, 'name' => 'Ramraj', 'code' => 'RAM'])->id]);
        Barcode::whereKey($item['barcodeId'])->update(['size' => '42', 'color_name' => 'White', 'design_no' => 'D-77']);
        $invoice = $this->document('dealer-invoices', 2, ['soNo' => 'SO-9']);
        $return = $this->document('dealer-invoice-returns', 1, ['dealerInvoiceId' => $invoice['id']]);
        $receipt = $this->postJson('/api/dealer-receipts', ['customer_id' => $this->dealer->id, 'amount' => 50, 'mode' => 'CASH'])->assertCreated()->json('data');

        $details = ['brand_name' => 'Ramraj', 'size_name' => '42', 'colour_name' => 'White', 'design_no' => 'D-77'];
        foreach ([$invoice, $return, $this->getJson("/api/dealer-invoices/{$invoice['id']}")->json('data'), $this->getJson("/api/dealer-invoice-returns/{$return['id']}")->json('data')] as $paper) {
            $this->assertEquals($details, array_intersect_key($paper['items'][0], $details));
            $this->assertSame('Erode', $paper['customer']['city']);
        }
        $this->assertSame($invoice['bill_no'], $return['dealer_invoice']['bill_no']);
        $this->assertSame($invoice['bill_no'], $this->getJson('/api/dealer-invoice-returns')->json('data.0.dealer_invoice.bill_no'));
        foreach ([$receipt, $this->getJson("/api/dealer-receipts/{$receipt['id']}")->json('data')] as $paper) {
            $this->assertSame(['4 Bazaar Street', 'Erode', '638001', '9876543210', '33ABCDE1234F1Z5'],
                [$paper['customer']['address'], $paper['customer']['city'], $paper['customer']['pincode'], $paper['customer']['phone'], $paper['customer']['gstin']]);
        }
    }
}
