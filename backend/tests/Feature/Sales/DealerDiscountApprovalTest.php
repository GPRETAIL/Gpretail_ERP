<?php

namespace Tests\Feature\Sales;

use App\Models\ApprovalLimit;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Tax;
use App\Models\User;
use App\Services\Approvals\ApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Dealer invoices follow the POS rule: a discount beyond the user's limit waits for a supervisor/manager approval. */
class DealerDiscountApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_discount_over_the_limit_needs_approval_then_saves_with_the_token(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        $storeId = $fixture['store']->id;
        ApprovalLimit::create(['store_id' => $storeId, 'role' => 'cashier', 'max_discount_percent' => 5, 'max_refund_amount' => 0]);
        $make = fn (string $name, string $role) => User::create(['name' => $name, 'username' => strtolower(str_replace(' ', '-', $name)), 'email' => strtolower(str_replace(' ', '', $name)).'@example.test',
            'password' => 'temporary-test-only', 'role' => $role, 'store_id' => $storeId, 'is_active' => true]);
        $cashier = $make('Dealer Cashier', 'cashier');
        $supervisor = $make('Dealer Supervisor', 'supervisor');
        $customerId = Customer::create(['store_id' => $storeId, 'code' => 'D-1', 'name' => 'Dealer'])->id;
        $item = $fixture['items'][0];
        $bill = fn (array $extra = []) => ['customerId' => $customerId, 'items' => [['barcodeId' => $item['barcodeId'], 'qty' => 1, 'price' => 100, 'discount' => 4]], ...$extra];

        Sanctum::actingAs($cashier);
        $this->postJson('/api/dealer-invoices', $bill())->assertCreated(); // 4%: inside the 5% limit
        $this->postJson('/api/dealer-invoices', $bill(['addlDiscount' => 6]))->assertStatus(428)
            ->assertJsonPath('code', 'APPROVAL_REQUIRED')->assertJsonPath('details.requested_percent', 10);

        $approvals = app(ApprovalService::class);
        $request = $approvals->createRequest($cashier, $storeId, 'pos_discount', ['requested_percent' => 10]);
        $approvals->approve($request, $supervisor);
        $token = $approvals->issueToken($request);

        $this->postJson('/api/dealer-invoices', $bill(['addlDiscount' => 6, 'approvalToken' => $token]))->assertCreated();
    }

    public function test_leaving_the_tax_out_or_returning_goods_nobody_bought_needs_an_approval_too(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        $storeId = $fixture['store']->id;
        ApprovalLimit::create(['store_id' => $storeId, 'role' => 'cashier', 'max_discount_percent' => 5, 'max_refund_amount' => 200, 'allow_no_receipt_refund' => false]);
        $cashier = User::create(['name' => 'Till', 'username' => 'till', 'email' => 'till@example.test', 'password' => 'temporary-test-only', 'role' => 'cashier', 'store_id' => $storeId, 'is_active' => true]);
        $customerId = Customer::create(['store_id' => $storeId, 'code' => 'D-1', 'name' => 'Dealer'])->id;
        $item = $fixture['items'][0];
        $tax = Tax::create(['store_id' => $storeId, 'code' => 'GST18', 'name' => 'GST 18%', 'type' => 'GST', 'rate' => 18, 'is_active' => true]);
        Product::whereKey($item['productId'])->update(['tax_id' => $tax->id, 'sales_tax_id' => $tax->id]);
        Sanctum::actingAs($cashier);

        $sell = fn (array $line, float $paid = 118) => $this->postJson('/api/pos-sales', ['saleSaveAs' => 'paid_settled', 'cashAmount' => $paid, 'items' => [[...$item, ...$line]]]);
        $sell(['tax' => 18])->assertCreated();
        $sell(['tax' => 0], 100)->assertStatus(428);
        $sell(['tax' => 18, 'taxInclusive' => true], 100)->assertStatus(428);
        $this->postJson('/api/pos-sales', ['taxInclusive' => true, 'saleSaveAs' => 'paid_settled', 'cashAmount' => 118, 'items' => [[...$item, 'tax' => 18]]])
            ->assertCreated()->assertJsonPath('data.grand_total', '118.00'); // Only POS Old itself says all its prices include the tax.
        $this->postJson('/api/pos-old-sales', ['customerMode' => 'walkin', 'paymentMode' => 'cash', 'paidCash' => 100, 'isExchange' => false,
            'items' => [['barcodeId' => $item['productId'], 'variantId' => $item['variantId'], 'barcode' => 'TEMP-PERF-0001', 'productName' => 'Item', 'mrp' => 100, 'qty' => 1, 'price' => 100, 'tax' => 18]]])->assertCreated();

        $line = ['barcodeId' => $item['barcodeId'], 'qty' => 1, 'price' => 100];
        $this->postJson('/api/dealer-invoices', ['customerId' => $customerId, 'items' => [[...$line, 'tax' => 0]]])->assertStatus(428);
        $invoice = $this->postJson('/api/dealer-invoices', ['customerId' => $customerId, 'items' => [$line]])->assertCreated()->json('data.id');

        // Without the invoice anybody's debt could be taken off with made-up goods.
        $return = fn (array $extra = []) => $this->postJson('/api/dealer-invoice-returns', ['customerId' => $customerId, 'items' => [$line], ...$extra]);
        $return()->assertStatus(428)->assertJsonPath('action', 'pos_refund')->assertJsonPath('details.without_receipt', true);
        $return(['dealerInvoiceId' => $invoice])->assertCreated();
    }
}
