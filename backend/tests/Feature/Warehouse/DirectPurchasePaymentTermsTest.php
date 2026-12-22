<?php

namespace Tests\Feature\Warehouse;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** How a direct purchase is paid: credit with a due date, paid in full, or part paid now and the rest on credit. */
class DirectPurchasePaymentTermsTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($this->fixture['user']);
        $this->supplierId = $this->postJson('/api/suppliers', ['name' => 'Terms Mill', 'code' => 'DP-TERMS'])->assertCreated()->json('data.id');
    }

    private function payload(array $terms): array
    {
        return ['companyId' => $this->fixture['store']->id, 'supplierId' => $this->supplierId, 'purchaseType' => 'Direct', 'invoiceNo' => 'T-'.uniqid(),
            'invoiceDate' => '2026-12-01', 'taxLines' => [], 'billValue' => 6000, 'purDiscount' => 0, 'total' => 6000,
            'items' => [['sNo' => 1, 'productId' => $this->fixture['items'][0]['productId'], 'qty' => 100, 'cost' => 60, 'price' => 100, 'amount' => 6000]],
        ] + $terms;
    }

    public function test_credit_keeps_the_bill_unpaid_with_a_due_date(): void
    {
        $data = $this->postJson('/api/direct-purchases', $this->payload(['paymentType' => 'CREDIT', 'creditDays' => 30]))->assertCreated()->json('data');
        $this->assertSame('CREDIT', $data['payment_type']);
        $this->assertSame(30, (int) $data['credit_days']);
        $this->assertStringStartsWith('2026-12-31', $data['due_date']);
        $this->assertSame('UNPAID', $data['payment_status']);
        $this->assertSame(0, DB::table('supplier_payments')->count());
    }

    public function test_no_payment_type_is_credit_as_before(): void
    {
        $data = $this->postJson('/api/direct-purchases', $this->payload([]))->assertCreated()->json('data');
        $this->assertSame('CREDIT', $data['payment_type']);
        $this->assertNull($data['due_date']);
    }

    public function test_cash_pays_the_whole_bill_through_a_supplier_payment(): void
    {
        $data = $this->postJson('/api/direct-purchases', $this->payload(['paymentType' => 'CASH']))->assertCreated()->json('data');
        $this->assertSame('PAID', $data['payment_status']);
        $this->assertEquals(6000, (float) $data['paid_amount']);
        $payment = DB::table('supplier_payments')->first();
        $this->assertSame('CASH', $payment->payment_mode);
        $this->assertEquals(6000, (float) $payment->amount);
        $this->assertSame(1, DB::table('supplier_payment_items')->where('direct_purchase_id', $data['id'])->count());
    }

    public function test_cheque_needs_its_number(): void
    {
        $this->postJson('/api/direct-purchases', $this->payload(['paymentType' => 'CHEQUE']))->assertStatus(422)->assertJsonPath('errors.cheque_no.0', 'Enter the cheque number.');
        $data = $this->postJson('/api/direct-purchases', $this->payload(['paymentType' => 'CHEQUE', 'chequeNo' => '004512', 'chequeDate' => '2026-12-05']))->assertCreated()->json('data');
        $this->assertSame('PAID', $data['payment_status']);
        $this->assertSame('004512', DB::table('supplier_payments')->value('reference_no'));
    }

    public function test_part_paid_records_the_part_and_leaves_the_rest_on_credit(): void
    {
        $data = $this->postJson('/api/direct-purchases', $this->payload(['paymentType' => 'PART', 'paidNow' => 2000, 'paidBy' => 'UPI', 'creditDays' => 15]))->assertCreated()->json('data');
        $this->assertSame('PARTIAL', $data['payment_status']);
        $this->assertEquals(2000, (float) $data['paid_amount']);
        $this->assertStringStartsWith('2026-12-16', $data['due_date']);
        $this->assertSame('UPI', DB::table('supplier_payments')->value('payment_mode'));

        $this->postJson('/api/direct-purchases', $this->payload(['paymentType' => 'PART', 'paidNow' => 6000, 'paidBy' => 'CASH']))->assertStatus(422)->assertJsonValidationErrors('paid_now');
        $this->postJson('/api/direct-purchases', $this->payload(['paymentType' => 'LATER']))->assertStatus(422)->assertJsonValidationErrors('payment_type');
    }

    public function test_terms_can_change_after_saving(): void
    {
        $id = $this->postJson('/api/direct-purchases', $this->payload(['paymentType' => 'CREDIT', 'creditDays' => 30]))->assertCreated()->json('data.id');
        $this->putJson("/api/direct-purchases/$id", ['creditDays' => 45])->assertOk();
        $this->assertStringStartsWith('2027-01-15', (string) DB::table('direct_purchases')->where('id', $id)->value('due_date'));
        $this->putJson("/api/direct-purchases/$id", ['creditDays' => 900])->assertStatus(422);
    }

    public function test_whole_lists_leave_out_what_the_screen_does_not_use(): void
    {
        $store = $this->fixture['store'];
        $id = $this->postJson('/api/direct-purchases', $this->payload([]))->assertCreated()->json('data.id');

        $this->getJson('/api/direct-purchases?all=true&view=summary')->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.company.name', $store->name)->assertJsonPath('data.0.supplier.name', 'Terms Mill')
            ->assertJsonPath('data.0.barcodes_count', 0)->assertJsonMissingPath('data.0.items');
        $this->getJson('/api/direct-purchases?all=true')->assertOk()->assertJsonPath('data.0.items.0.product.name', 'TEMP Performance Item 1');
        $this->getJson('/api/direct-purchases?limit=1&company_id='.$store->id)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/direct-purchases?limit=1&company_id='.($store->id + 1))->assertForbidden();
        $this->assertSame(['id', 'code', 'name'], array_keys($this->getJson('/api/products?all=true&view=names')->assertOk()->json('data.0')));
    }
}
