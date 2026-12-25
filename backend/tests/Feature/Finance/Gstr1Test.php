<?php

namespace Tests\Feature\Finance;

use App\Models\PosReturn;
use App\Models\PosReturnItem;
use App\Models\User;
use App\Support\Gst\GstStates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

class Gstr1Test extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private int $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(2);
        $this->store = $this->fixture['store']->id;
        DB::table('stores')->where('id', $this->store)->update(['gstin' => '33ABCDE1234F1Z5', 'state' => 'Tamil Nadu']);
        DB::table('products')->where('id', $this->fixture['items'][0]['productId'])->update(['hsn_code' => '6109', 'unit' => 'pcs']);
        DB::table('products')->where('id', $this->fixture['items'][1]['productId'])->update(['hsn_code' => '6203', 'unit' => 'pcs']);
        Sanctum::actingAs($this->fixture['user']);
        $this->travelTo(Carbon::parse('2026-11-10 06:00:00'));
    }

    private function customer(string $name, ?string $gstin, ?string $state = null): int
    {
        return DB::table('customers')->insertGetId(['name' => $name, 'code' => 'C'.random_int(100000, 999999), 'phone' => (string) random_int(7000000000, 9999999999),
            'gstin' => $gstin, 'state' => $state, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** $qty units of item $index at $price each, with $tax % GST added on top. */
    private function sale(int $index, int $qty, float $tax, array $overrides = [], float $price = 100): array
    {
        $total = round($qty * $price * (1 + $tax / 100), 2);

        $response = $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => $total,
            'items' => [[...$this->fixture['items'][$index], 'qty' => $qty, 'price' => $price, 'tax' => $tax]], ...$overrides]);
        $this->assertSame(201, $response->status(), (string) $response->getContent());

        return $response->json('data');
    }

    private function gstr1(): array
    {
        return $this->getJson('/api/gst/gstr1?month=2026-11')->assertOk()->json('data');
    }

    public function test_sales_are_split_into_b2b_b2cl_and_b2cs_with_the_right_place_of_supply_and_tax(): void
    {
        $registered = $this->customer('Karnataka Traders', '29AAACK1234M1Z2');
        $farBuyer = $this->customer('Kerala Walk-in', null, 'Kerala');

        $this->sale(0, 2, 5);                                                   // walk-in, intra-state: 200 + 5 CGST + 5 SGST
        $this->sale(1, 1, 12, ['customerId' => $registered, 'igst' => true]);  // registered, inter-state: 100 + 12 IGST
        $this->sale(0, 110, 5, ['customerId' => $farBuyer, 'igst' => true], 1000);  // 1,10,000 + 5,500 IGST: above the B2CL limit

        $data = $this->gstr1();

        $this->assertSame('33ABCDE1234F1Z5', $data['store']['gstin']);
        $this->assertSame('33-Tamil Nadu', $data['store']['state']);

        $this->assertCount(1, $data['b2b']);
        $b2b = $data['b2b'][0];
        $this->assertSame('29AAACK1234M1Z2', $b2b['gstin']);
        $this->assertSame('29-Karnataka', $b2b['place_of_supply']);
        $this->assertEquals(12, $b2b['rate']);
        $this->assertEquals(100, $b2b['taxable']);
        $this->assertEquals(12, $b2b['igst']);
        $this->assertEquals(0, $b2b['cgst']);

        $this->assertCount(1, $data['b2cl']);
        $this->assertSame('32-Kerala', $data['b2cl'][0]['place_of_supply']);
        $this->assertEquals(110000, $data['b2cl'][0]['taxable']);
        $this->assertEquals(5500, $data['b2cl'][0]['igst']);

        $this->assertCount(1, $data['b2cs']);
        $b2cs = $data['b2cs'][0];
        $this->assertSame('33-Tamil Nadu', $b2cs['place_of_supply']);
        $this->assertEquals(5, $b2cs['rate']);
        $this->assertEquals(200, $b2cs['taxable']);
        $this->assertEquals(5, $b2cs['cgst']);
        $this->assertEquals(5, $b2cs['sgst']);

        $this->assertEquals(110300, $data['summary']['total']['taxable']);
        $this->assertEquals(5522, $data['summary']['total']['tax']);
    }

    public function test_returns_become_credit_notes_for_registered_customers_and_reduce_b2cs_for_walk_ins(): void
    {
        $registered = $this->customer('Karnataka Traders', '29AAACK1234M1Z2');
        $b2bSale = $this->sale(1, 2, 12, ['customerId' => $registered, 'igst' => true]);
        $walkIn = $this->sale(0, 3, 5);

        foreach ([[$b2bSale, 1, 'RET-B2B', 12, 112, 1], [$walkIn, 0, 'RET-B2C', 5, 105, 0]] as [$sale, $item, $no, $rate, $subtotal, $index]) {
            $return = PosReturn::create(['store_id' => $this->store, 'pos_sale_id' => $sale['id'], 'return_no' => $no, 'return_date' => now(),
                'total_refund' => $subtotal, 'refund_mode' => 'CASH', 'status' => 'COMPLETED']);
            PosReturnItem::create(['pos_return_id' => $return->id, 'product_id' => $this->fixture['items'][$index]['productId'], 'quantity' => 1,
                'refund_price' => 100, 'tax_rate' => $rate, 'tax_amount' => $subtotal - 100, 'subtotal' => $subtotal]);
        }

        $data = $this->gstr1();

        $this->assertCount(1, $data['cdnr']);
        $this->assertSame('RET-B2B', $data['cdnr'][0]['doc_no']);
        $this->assertSame('29AAACK1234M1Z2', $data['cdnr'][0]['gstin']);
        $this->assertNotEmpty($data['cdnr'][0]['original_no']);
        $this->assertEquals(100, $data['cdnr'][0]['taxable']);
        $this->assertEquals(12, $data['cdnr'][0]['igst']);

        // The walk-in return is not listed on its own: 3 sold less 1 returned leaves 200 taxable in B2CS.
        $this->assertCount(1, $data['b2cs']);
        $this->assertEquals(200, $data['b2cs'][0]['taxable']);
        $this->assertEquals(5, $data['b2cs'][0]['cgst'] + $data['b2cs'][0]['sgst'] - 5);

        // HSN: B2B 6203 is 2 sold less 1 returned; B2C 6109 is 3 less 1.
        $this->assertSame([['6203', 1.0, 100.0]], collect($data['hsn_b2b'])->map(fn ($r) => [$r['hsn'], (float) $r['qty'], (float) $r['taxable']])->all());
        $this->assertSame([['6109', 2.0, 200.0]], collect($data['hsn_b2c'])->map(fn ($r) => [$r['hsn'], (float) $r['qty'], (float) $r['taxable']])->all());

        // Net: (200 + 300) sales less (100 + 100) returns.
        $this->assertEquals(300, $data['summary']['total']['taxable']);
        $this->assertCount(2, $data['docs']);
        $this->assertSame(['Invoices for outward supply', 'Credit note'], array_column($data['docs'], 'nature'));
    }

    /** A dealer bill's tax line, discount and charge are in the return as they are in the books. */
    public function test_a_dealer_bill_is_reported_with_its_own_tax_line_discount_and_charge(): void
    {
        $dealer = $this->customer('Karnataka Dealer', '29AAACK1234M1Z2');
        DB::table('customers')->where('id', $dealer)->update(['store_id' => $this->store]);
        $gst18 = DB::table('taxes')->insertGetId(['name' => 'GST 18', 'code' => 'G18X', 'store_id' => $this->store, 'rate' => 18, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $line = fn (int $index, float $price, float $tax) => ['barcodeId' => $this->fixture['items'][$index]['barcodeId'], 'qty' => 1, 'price' => $price, 'tax' => $tax, 'discount' => 0];
        $bill = ['customerId' => $dealer, 'addlDiscount' => 50, 'addlCharge' => 30, 'taxLines' => [['taxTypeId' => $gst18, 'taxValue' => 100, 'taxDiscount' => 0]]];
        $first = $this->postJson('/api/dealer-invoices', $bill + ['items' => [$line(0, 600, 18), $line(1, 400, 18)]])->assertCreated()->json('data.id');

        $report = $this->gstr1();
        $this->assertCount(1, $report['b2b']);
        $this->assertEquals([1178, 980, 198], [$report['b2b'][0]['doc_value'], $report['b2b'][0]['taxable'], $report['b2b'][0]['igst']]);
        $this->assertEqualsCanonicalizing([588, 392], collect($report['hsn_b2b'])->pluck('taxable')->all());
        $number = DB::table('dealer_invoices')->where('id', $first)->value('invoice_no');
        $this->assertSame(preg_replace('/^.*-20(\d{6}-)/', 'D$1', $number), $report['b2b'][0]['doc_no']);
        $this->assertNotEmpty(collect($report['warnings'])->filter(fn ($text) => str_contains($text, $report['b2b'][0]['doc_no'])));
        $threeB = $this->getJson('/api/gst/gstr3b?month=2026-11')->assertOk()->json('data');
        $this->assertEquals([980, 198], [$threeB['outward']['taxable']['taxable'], $threeB['outward']['taxable']['igst']]);

        // GST only on the bill, not on its items: the bill's rate is reported, and there is nothing to warn about.
        $this->postJson('/api/dealer-invoices', ['customerId' => $dealer, 'taxLines' => [['taxTypeId' => $gst18, 'taxValue' => 1000, 'taxDiscount' => 0]],
            'items' => [$line(0, 600, 0), $line(1, 400, 0)]])->assertCreated();
        $second = collect($this->gstr1()['b2b'])->firstWhere('doc_value', 1180);
        $this->assertEquals([18, 1000, 180], [$second['rate'], $second['taxable'], $second['igst']]);
        $books = DB::table('voucher_lines as l')->join('vouchers as v', 'v.id', '=', 'l.voucher_id')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('v.source_type', 'dealer_invoice')->where('a.name', 'like', 'Output%')->sum('l.credit');
        $this->assertEquals($books, $this->gstr1()['summary']['total']['tax']);
    }

    /** The month is the India month, like in the books, and bills carry the number the customer has. */
    public function test_a_bill_just_after_midnight_belongs_to_the_new_month_and_shows_its_printed_number(): void
    {
        $this->travelTo(Carbon::parse('2026-11-30 18:30:00')); // 1 December 00:00 in India.
        $sale = $this->sale(0, 1, 5, ['customerId' => $this->customer('Karnataka Traders', '29AAACK1234M1Z2'), 'igst' => true]);

        $this->assertSame([], $this->gstr1()['b2b']);
        $december = $this->getJson('/api/gst/gstr1?month=2026-12')->assertOk()->json('data');
        $bill = DB::table('pos_sales')->where('id', $sale['id'])->value('invoice_no');
        $this->assertSame(['2026-12-01', preg_replace('/^.*-20(\d{6}-)/', '$1', $bill)], [$december['b2b'][0]['doc_date'], $december['b2b'][0]['doc_no']]);
        $this->assertLessThanOrEqual(16, strlen($december['b2b'][0]['doc_no']));
        $this->assertSame([1, $december['b2b'][0]['doc_no']], [$december['docs'][0]['total'], $december['docs'][0]['from']]);
        $this->assertEquals(100, $this->getJson('/api/gst/gstr3b?month=2026-12')->assertOk()->json('data.outward.taxable.taxable'));
    }

    public function test_cancelled_bills_are_left_out_but_counted_in_documents_issued(): void
    {
        $this->sale(0, 1, 5);
        $cancelled = $this->sale(0, 4, 5);
        DB::table('pos_sales')->where('id', $cancelled['id'])->update(['status' => 'CANCELLED']);

        $data = $this->gstr1();

        $this->assertEquals(100, $data['summary']['total']['taxable']);
        $this->assertSame(2, $data['docs'][0]['total']);
        $this->assertSame(1, $data['docs'][0]['cancelled']);
        $this->assertSame(1, $data['docs'][0]['net_issued']);
    }

    public function test_other_months_and_other_stores_are_not_included(): void
    {
        $this->sale(0, 1, 5);
        $this->travelTo(Carbon::parse('2026-12-02 06:00:00'));
        $this->sale(0, 5, 5);

        $this->assertEquals(100, $this->gstr1()['summary']['total']['taxable']);
    }

    public function test_missing_gstin_hsn_and_state_are_flagged(): void
    {
        DB::table('stores')->where('id', $this->store)->update(['gstin' => null, 'state' => null]);
        DB::table('products')->where('id', $this->fixture['items'][0]['productId'])->update(['hsn_code' => null]);
        $this->sale(0, 1, 5);

        $warnings = implode(' ', $this->gstr1()['warnings']);

        $this->assertStringContainsString('no valid GSTIN', $warnings);
        $this->assertStringContainsString('without an HSN code', $warnings);
        $this->assertStringContainsString('state could not be matched', $warnings);
    }

    public function test_only_managers_and_accountants_open_gstr1(): void
    {
        foreach (['cashier' => 403, 'supervisor' => 403, 'accountant' => 200, 'manager' => 200] as $role => $status) {
            $user = User::create(['name' => "TEMP $role", 'username' => "temp-$role", 'email' => "$role@example.test", 'password' => 'temporary-test-only',
                'role' => $role, 'store_id' => $this->store, 'is_active' => true]);
            Sanctum::actingAs($user);
            $this->getJson('/api/gst/gstr1?month=2026-11')->assertStatus($status);
        }
    }

    public function test_the_month_must_be_valid(): void
    {
        $this->getJson('/api/gst/gstr1?month=2026-13')->assertUnprocessable();
    }

    public function test_state_codes_resolve_from_gstin_name_and_code(): void
    {
        $this->assertSame('33', GstStates::fromGstin('33ABCDE1234F1Z5'));
        $this->assertNull(GstStates::fromGstin('not-a-gstin'));
        $this->assertSame('21', GstStates::code('Orissa'));
        $this->assertSame('29', GstStates::code('karnataka'));
        $this->assertSame('07', GstStates::code('7'));
        $this->assertSame('33-Tamil Nadu', GstStates::label('33'));
        $this->assertNull(GstStates::code('Atlantis'));
    }
}
