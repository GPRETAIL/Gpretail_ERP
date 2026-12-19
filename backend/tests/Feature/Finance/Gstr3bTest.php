<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use App\Services\Gst\Gstr3bBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

class Gstr3bTest extends TestCase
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
        Sanctum::actingAs($this->fixture['user']);
        $this->travelTo(Carbon::parse('2026-11-10 06:00:00'));
    }

    private function sale(int $qty, float $tax, array $overrides = []): void
    {
        $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(), 'saleSaveAs' => 'paid_settled', 'cashAmount' => round($qty * 100 * (1 + $tax / 100), 2),
            'items' => [[...$this->fixture['items'][0], 'qty' => $qty, 'tax' => $tax]], ...$overrides])->assertCreated();
    }

    private function supplier(?string $gstin, ?string $state = null): int
    {
        return DB::table('suppliers')->insertGetId(['name' => 'Supplier '.Str::random(4), 'code' => 'S'.random_int(10000, 99999),
            'gstin' => $gstin, 'state' => $state, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function purchaseInvoice(int $supplier, float $goods, float $tax, string $status = 'RECEIVED'): void
    {
        DB::table('purchase_invoices')->insert(['store_id' => $this->store, 'supplier_id' => $supplier, 'invoice_no' => 'PI-'.Str::random(5),
            'invoice_date' => '2026-11-05', 'subtotal' => $goods, 'tax_amount' => $tax, 'grand_total' => $goods + $tax, 'status' => $status,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function gstr3b(): array
    {
        return $this->getJson('/api/gst/gstr3b?month=2026-11')->assertOk()->json('data');
    }

    public function test_outward_tax_comes_from_sales_less_returns_and_splits_taxable_from_nil_rated(): void
    {
        $this->sale(10, 5);   // 1,000 taxable, 25 + 25
        $this->sale(2, 0);    // 200 nil-rated

        $data = $this->gstr3b();

        $this->assertEquals(1000, $data['outward']['taxable']['taxable']);
        $this->assertEquals(25, $data['outward']['taxable']['cgst']);
        $this->assertEquals(25, $data['outward']['taxable']['sgst']);
        $this->assertEquals(200, $data['outward']['nil_exempt']['taxable']);
        $this->assertEquals(0, $data['outward']['nil_exempt']['cgst']);
    }

    public function test_inter_state_sales_to_unregistered_buyers_are_listed_by_place_of_supply(): void
    {
        $buyer = DB::table('customers')->insertGetId(['name' => 'Kerala buyer', 'code' => 'C1', 'phone' => '9000000001', 'state' => 'Kerala',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->sale(3, 12, ['customerId' => $buyer, 'igst' => true]);

        $rows = $this->gstr3b()['inter_state_b2c'];

        $this->assertSame([['32-Kerala', 300.0, 36.0]], array_map(fn ($r) => [$r['place_of_supply'], (float) $r['taxable'], (float) $r['igst']], $rows));
    }

    public function test_input_credit_comes_from_purchases_less_returns_and_cancelled_ones_are_left_out(): void
    {
        $local = $this->supplier('33LOCAL1234F1Z5');
        $karnataka = $this->supplier('29KARNA1234F1Z5');
        $this->purchaseInvoice($local, 1000, 50);          // same state: 25 + 25
        $this->purchaseInvoice($karnataka, 2000, 240);     // other state: 240 IGST
        $this->purchaseInvoice($local, 5000, 900, 'CANCELLED');
        $returnId = DB::table('purchase_returns')->insertGetId(['store_id' => $this->store, 'supplier_id' => $local, 'return_no' => 'PR-1',
            'return_date' => '2026-11-08', 'total_amount' => 200, 'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchase_return_items')->insert(['purchase_return_id' => $returnId, 'product_id' => $this->fixture['items'][0]['productId'],
            'quantity' => 2, 'rate' => 100, 'tax_amount' => 10, 'total' => 210, 'created_at' => now(), 'updated_at' => now()]);

        $itc = $this->gstr3b()['itc']['net'];

        $this->assertEquals(240, $itc['igst']);
        $this->assertEquals(20, $itc['cgst']);   // 25 less 5 returned
        $this->assertEquals(20, $itc['sgst']);
    }

    public function test_tax_to_pay_is_output_less_credit_and_purchases_without_gst_are_exempt_inward(): void
    {
        $this->sale(10, 18);                                  // output 90 CGST + 90 SGST
        $this->purchaseInvoice($this->supplier('33LOCAL1234F1Z5'), 500, 50);   // credit 25 + 25
        $this->purchaseInvoice($this->supplier(null, 'Tamil Nadu'), 300, 0);  // no GST: exempt inward, same state

        $data = $this->gstr3b();

        $this->assertEquals(65, $data['payment']['cash']['cgst']);
        $this->assertEquals(65, $data['payment']['cash']['sgst']);
        $this->assertEquals(130, $data['payment']['cash']['total']);
        $this->assertEquals(300, $data['exempt_inward']['intra']);
        $this->assertEquals(0, $data['exempt_inward']['inter']);
    }

    public function test_set_off_uses_igst_credit_first_and_never_cgst_for_sgst(): void
    {
        $setOff = app(Gstr3bBuilder::class)->setOff(['igst' => 100, 'cgst' => 300, 'sgst' => 300], ['igst' => 250, 'cgst' => 100, 'sgst' => 500]);

        // IGST credit: 100 on IGST, 150 left goes to CGST, where its own credit (100) falls short of 300.
        $this->assertEquals(['igst' => 100, 'cgst' => 150, 'sgst' => 0], $setOff['credit_used']['igst']);
        $this->assertEquals(100, $setOff['credit_used']['cgst']['cgst']);
        $this->assertEquals(300, $setOff['credit_used']['sgst']['sgst']);
        $this->assertEquals(['igst' => 0, 'cgst' => 50, 'sgst' => 0, 'total' => 50], $setOff['cash']);
        // SGST credit is left over and carried forward; it was not used to pay CGST.
        $this->assertEquals(200, $setOff['credit_carried_forward']['sgst']);
    }

    public function test_credit_above_liability_is_carried_forward_and_nothing_is_paid(): void
    {
        $setOff = app(Gstr3bBuilder::class)->setOff(['igst' => 0, 'cgst' => 40, 'sgst' => 40], ['igst' => 0, 'cgst' => 100, 'sgst' => 100]);

        $this->assertEquals(0, $setOff['cash']['total']);
        $this->assertEquals(60, $setOff['credit_carried_forward']['cgst']);
        $this->assertEquals(60, $setOff['credit_carried_forward']['sgst']);
    }

    public function test_purchases_from_suppliers_without_gstin_are_flagged(): void
    {
        $this->purchaseInvoice($this->supplier(null, 'Tamil Nadu'), 1000, 50);

        $this->assertStringContainsString('without a valid GSTIN', implode(' ', $this->gstr3b()['warnings']));
    }

    public function test_only_managers_and_accountants_open_gstr3b(): void
    {
        foreach (['cashier' => 403, 'accountant' => 200, 'manager' => 200] as $role => $status) {
            $user = User::create(['name' => "TEMP $role", 'username' => "temp-$role", 'email' => "$role@example.test", 'password' => 'temporary-test-only',
                'role' => $role, 'store_id' => $this->store, 'is_active' => true]);
            Sanctum::actingAs($user);
            $this->getJson('/api/gst/gstr3b?month=2026-11')->assertStatus($status);
        }
    }
}
