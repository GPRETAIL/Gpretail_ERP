<?php

namespace Tests\Feature\Warehouse;

use App\Models\DirectPurchase;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Direct Purchase Search > Upload: the button posts the plain list of rows, and each row that cannot be used is named. */
class DirectPurchaseUploadTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($this->fixture['user']);
    }

    public function test_the_plain_list_is_saved_with_typed_amounts_and_dates(): void
    {
        $millId = $this->postJson('/api/suppliers', ['name' => 'Erode Mill', 'code' => 'EM-1'])->assertCreated()->json('data.id');
        $store = $this->fixture['store'];

        $this->postJson('/api/direct-purchases/bulk', [
            ['company_id' => $store->name, 'supplier_name' => 'erode mill', 'purchase_type' => 'UAN/GLN', 'invoice_no' => 'INV-1', 'invoice_date' => '01-12-2026',
                'lr_date' => '2026-12-02', 'bundles' => '3', 'bill_value' => '1,25,000.50', 'bill_tax' => '₹ 6,250', 'pur_discount' => 1250.5, 'total' => '1,30,000.00'],
            ['supplier_name' => 'New Mill', 'invoice_no' => 77, 'bill_value' => 1000, 'other_charges' => 50, 'bill_tax' => 50, 'pur_discount_perc' => 10],
        ])->assertCreated()->assertJsonPath('created', 2)->assertJsonPath('data.skipped', []);

        $first = DirectPurchase::where('invoice_no', 'INV-1')->sole();
        $this->assertSame([$millId, $store->id, 'uan_gln', '2026-12-01', '2026-12-02', 3],
            [(int) $first->supplier_id, (int) $first->store_id, $first->purchase_type, $first->invoice_date->toDateString(), $first->lr_date->toDateString(), $first->bundles]);
        $this->assertSame(['125000.50', '125000.50', '6250.00', '6250.00', '1250.50', '1250.50', '130000.00', '130000.00'],
            [$first->bill_value, $first->subtotal, $first->bill_tax, $first->tax_amount, $first->pur_discount, $first->discount_amount, $first->total, $first->total_amount]);
        $this->assertSame(['UNPAID', 'CREDIT', '0.00'], [$first->payment_status, $first->payment_type, $first->paid_amount]);

        // No total in the file: value, charges and tax, less the discount.
        $second = DirectPurchase::where('invoice_no', '77')->sole();
        $this->assertSame(['100.00', '1000.00', 'New Mill'], [$second->pur_discount, $second->total, $second->supplier->name]);
        $this->assertSame(1, Supplier::where('name', 'like', 'erode mill')->count());
    }

    public function test_rows_that_cannot_be_read_are_left_out_and_named(): void
    {
        $good = ['supplier_name' => 'Erode Mill', 'invoice_no' => 'INV-1', 'invoice_date' => '2026-12-01', 'total' => 500];
        $reply = $this->postJson('/api/direct-purchases/bulk', [
            $good,
            $good,
            ['supplier_name' => 'Erode Mill', 'total' => 'five hundred'],
            ['supplier_name' => 'Erode Mill', 'total' => 500, 'invoice_date' => '31-02-2026'],
            ['supplier_name' => 'Erode Mill', 'invoice_no' => 'INV-2'],
            ['invoice_no' => 'INV-3', 'total' => 10],
            ['supplier_name' => 'Erode Mill', 'total' => 500, 'company_id' => 'Another Shop'],
        ])->assertCreated()->assertJsonPath('created', 1)->json('data.skipped');

        $this->assertSame([3, 4, 5, 6, 7, 8], array_column($reply, 'row'));
        $messages = array_column($reply, 'message');
        $this->assertSame('Bill INV-1 of Erode Mill is already entered for this date.', $messages[0]);
        $this->assertSame('Total: "five hundred" is not an amount.', $messages[1]);
        $this->assertSame('Invoice date: "31-02-2026" is not a date. Type it like 31-03-2026.', $messages[2]);
        $this->assertSame('Fill in the bill total.', $messages[3]);
        $this->assertSame('Fill in the supplier name.', $messages[4]);
        $this->assertStringContainsString('Another Shop', $messages[5]);
        $this->assertSame(1, DirectPurchase::count());

        $this->postJson('/api/direct-purchases/bulk', [$good])->assertOk()->assertJsonPath('created', 0)->assertJsonCount(1, 'data.skipped');
    }
}
