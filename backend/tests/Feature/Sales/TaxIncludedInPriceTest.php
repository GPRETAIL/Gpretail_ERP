<?php

namespace Tests\Feature\Sales;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Tax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Master > Tax > "Sales price includes tax": new bills take the tax out of the price, saved ones keep what they were billed at. */
class TaxIncludedInPriceTest extends TestCase
{
    use RefreshDatabase;

    private array $item;

    private int $taxId;

    private int $customerId;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $this->item = $fixture['items'][0];
        $this->taxId = $this->postJson('/api/taxes', ['tax_code' => 'GST5', 'name' => 'GST 5%', 'tax_type' => 'GST', 'taxPercentage' => 5])->assertCreated()->json('data.id');
        // A product, its stock and its printed label from before the tick, priced 400.
        Product::whereKey($this->item['productId'])->update(['tax_id' => $this->taxId, 'sales_tax_id' => $this->taxId, 'selling_price' => 400, 'cost_price' => 300]);
        DB::table('product_variants')->where('id', $this->item['variantId'])->update(['selling_price' => 400]);
        DB::table('barcodes')->where('id', $this->item['barcodeId'])->update(['selling_price' => 400, 'final_price' => 400]);
        $this->customerId = Customer::create(['store_id' => $fixture['store']->id, 'code' => 'TAXED-1', 'name' => 'Taxed Customer'])->id;
    }

    private function tick(bool $on): void
    {
        $this->putJson("/api/taxes/{$this->taxId}", ['sales_price_includes_tax' => $on])->assertOk();
        $this->assertSame($on, $this->getJson("/api/taxes/{$this->taxId}")->assertOk()->json('data.sales_price_includes_tax'));
    }

    /** The line as POS builds it from the server's own answer for the scanned label. */
    private function line(float $qty = 1): array
    {
        $row = collect($this->getJson('/api/pos-sales/stock-products?barcode=TEMP-PERF-0001')->assertOk()->json('data'))->firstWhere('variantId', $this->item['variantId']);

        return [...$this->item, 'qty' => $qty, 'price' => 400, 'tax' => $row['tax'], 'taxInclusive' => $row['taxInclusive']];
    }

    private function sell(array $line, float $paid): object
    {
        $id = $this->postJson('/api/pos-sales', ['customerMode' => 'walkin', 'saleSaveAs' => 'paid_settled', 'paymentMode' => 'cash', 'cashAmount' => $paid, 'items' => [$line]])->assertCreated()->json('data.id');

        return DB::table('pos_sales')->where('id', $id)->first();
    }

    private function assertBill(object $bill, float $net, float $tax, float $total): void
    {
        $this->assertEqualsWithDelta([$net, $tax, $total], [(float) $bill->subtotal, (float) $bill->tax_amount, (float) $bill->grand_total], 0.001);
    }

    public function test_a_new_tax_and_every_tax_there_is_add_the_tax_on_top(): void
    {
        $this->assertFalse(Tax::find($this->taxId)->sales_price_includes_tax);
        $this->assertFalse(Tax::find($this->taxId)->purchase_cost_includes_tax);
        $this->assertBill($this->sell($this->line(), 420), 400, 20, 420);
    }

    public function test_a_label_printed_before_the_tick_bills_its_own_price_after_it_and_old_bills_stay(): void
    {
        $before = $this->sell($this->line(), 420);
        $this->tick(true);

        $after = $this->sell($this->line(), 400);
        $this->assertBill($after, 380.95, 19.05, 400);
        $line = DB::table('pos_sale_items')->where('pos_sale_id', $after->id)->first();
        $this->assertEqualsWithDelta([5, 19.05, 400], [(float) $line->tax_rate, (float) $line->tax_amount, (float) $line->subtotal], 0.001);
        $this->assertBill(DB::table('pos_sales')->where('id', $before->id)->first(), 400, 20, 420);

        // Each bill is refunded as it was billed, though the tick changed in between.
        $this->tick(false);
        foreach ([[$before->id, 420.0], [$after->id, 400.0]] as [$saleId, $paid]) {
            $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $saleId, 'items' => [['productId' => $this->item['productId'], 'variantId' => $this->item['variantId'], 'qty' => 1, 'price' => 400]]])->assertSuccessful();
            $this->assertEqualsWithDelta($paid, (float) DB::table('pos_returns')->where('pos_sale_id', $saleId)->value('total_refund'), 0.001);
        }
    }

    public function test_a_line_that_names_no_tax_follows_the_tick_and_one_that_names_only_a_rate_stays_on_top(): void
    {
        $this->tick(true);
        $this->assertBill($this->sell([...$this->item, 'price' => 400], 400), 380.95, 19.05, 400);
        // A page opened before the tick, or an offline bill made before it, printed 420 and must stay 420.
        $this->assertBill($this->sell([...$this->item, 'price' => 400, 'tax' => 5], 420), 400, 20, 420);
    }

    public function test_a_discount_comes_off_before_the_tax_is_taken_out(): void
    {
        $this->tick(true);
        $this->assertBill($this->sell([...$this->line(2), 'discount' => 170], 630), 600, 30, 630);
    }

    public function test_a_sales_approval_keeps_its_way_until_it_is_billed(): void
    {
        $this->tick(true);
        $id = $this->postJson('/api/sales-on-approval', ['customerMode' => 'existing', 'customerId' => $this->customerId, 'items' => [$this->line(2)]])->assertCreated()->json('data.id');
        $this->tick(false);
        $this->assertEqualsWithDelta(800, (float) DB::table('sales_approvals')->where('id', $id)->value('total_amount'), 0.001);
        $this->assertSame(1, (int) DB::table('sales_approval_items')->where('sales_approval_id', $id)->value('tax_inclusive'));
    }

    public function test_a_dealer_invoice_and_its_return_take_the_tax_out_of_the_price(): void
    {
        $this->tick(true);
        $line = ['barcodeId' => $this->item['barcodeId'], 'qty' => 2, 'price' => 400, 'discount' => 0];
        $invoice = $this->postJson('/api/dealer-invoices', ['customerId' => $this->customerId, 'items' => [$line]])->assertCreated()->json('data');
        $saved = DB::table('dealer_invoices')->where('id', $invoice['id'])->first();
        $this->assertBill($saved, 761.9, 38.1, 800);
        $this->assertEqualsWithDelta((float) $saved->grand_total, (float) $saved->subtotal - (float) $saved->discount_amount + (float) $saved->tax_amount, 0.001);

        $this->tick(false);
        $source = $this->getJson("/api/dealer-invoices/{$invoice['id']}")->assertOk()->json('data.items.0');
        $this->assertTrue($source['tax_inclusive']);
        $this->assertEquals(5, $source['tax_rate']);
        $return = $this->postJson('/api/dealer-invoice-returns', ['customerId' => $this->customerId, 'dealerInvoiceId' => $invoice['id'],
            'items' => [[...$line, 'tax' => $source['tax_rate'], 'taxInclusive' => $source['tax_inclusive']]]])->assertCreated()->json('data');
        $this->assertEquals(800, $return['grand_total']);
    }

    public function test_a_return_without_a_bill_pays_back_the_price_on_the_label(): void
    {
        $this->tick(true);
        $this->postJson('/api/pos-returns', ['standalone' => true, 'items' => [$this->line()]])->assertSuccessful();
        $this->assertEqualsWithDelta(400, (float) DB::table('pos_returns')->value('total_refund'), 0.001);
        $this->assertEqualsWithDelta(19.05, (float) DB::table('pos_return_items')->value('tax_amount'), 0.001);
    }

    public function test_every_list_a_selling_page_reads_says_how_the_price_is_taxed(): void
    {
        $this->tick(true);
        $offline = $this->getJson('/api/pos-sales/offline/catalog?kind=barcodes')->assertOk()->json('data.0');
        $this->assertTrue($offline['taxInclusive']);
        $this->assertTrue($this->getJson('/api/products?mode=dropdown&search=TEMP')->assertOk()->json('data.0.salesTax.sales_price_includes_tax'));
        $this->assertTrue($this->getJson('/api/products?page=1&limit=10')->assertOk()->json('data.0.sales_tax.sales_price_includes_tax'));
        Product::whereKey($this->item['productId'])->first()->replicate()->fill(['code' => 'SRV-1', 'barcode' => null, 'name' => 'Stitching', 'is_service' => true])->save();
        $this->assertTrue($this->getJson('/api/services')->assertOk()->json('data.0.tax_inclusive'));
        $label = collect($this->getJson('/api/barcodes/physical-stock?all=1&view=picker')->assertOk()->json('data'))->firstWhere('id', $this->item['barcodeId']);
        $this->assertTrue($label['tax_inclusive'] ?? null);
    }
}
