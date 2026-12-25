<?php

namespace Tests\Feature\Finance;

use App\Models\DirectPurchase;
use App\Models\PurchaseReturn;
use App\Services\Accounting\LedgerPoster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** What Supplier Payment, the dashboard and the bell say a shop owes its suppliers. */
class SupplierDuesTest extends TestCase
{
    use RefreshDatabase;

    private int $store;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(1);
        $this->store = $fixture['store']->id;
        Sanctum::actingAs($fixture['user']);
        $this->supplier = DB::table('suppliers')->insertGetId(['name' => 'TEMP Mill', 'code' => 'TEMP-MILL', 'phone' => '9000000001', 'store_id' => $this->store, 'created_at' => now(), 'updated_at' => now()]);
        $this->travelTo(Carbon::parse('2026-12-20 06:00:00'));
    }

    private function purchase(string $no, string $date, float $total, array $overrides = []): DirectPurchase
    {
        return DirectPurchase::create(['store_id' => $this->store, 'supplier_id' => $this->supplier, 'purchase_no' => $no, 'invoice_no' => "S-$no", 'purchase_date' => $date, 'invoice_date' => $date,
            'total_amount' => $total, 'tax_amount' => 0, 'paid_amount' => 0, 'payment_status' => 'UNPAID', 'status' => 'COMPLETED', 'invoice_workflow_status' => 'invoice_completed', ...$overrides]);
    }

    /** @return array<string, float> balance by bill number */
    private function pending(): array
    {
        return collect($this->getJson('/api/supplier-payments/pending?limit=50')->assertOk()->json('data'))->pluck('balance', 'invoice_no')->map(fn ($v) => (float) $v)->sortKeys()->all();
    }

    private function ledger(): float
    {
        return -round((float) DB::table('voucher_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('a.party_type', 'supplier')->where('a.party_id', $this->supplier)->selectRaw('SUM(l.debit - l.credit) as amount')->value('amount'), 2);
    }

    public function test_goods_sent_back_come_off_the_dues_like_in_the_ledger(): void
    {
        $old = $this->purchase('P-1', '2026-12-01', 400);
        $new = $this->purchase('P-2', '2026-12-10', 5900);
        PurchaseReturn::create(['store_id' => $this->store, 'supplier_id' => $this->supplier, 'return_no' => 'PR-1', 'return_date' => '2026-12-12', 'total_amount' => 500, 'tax_amount' => 0, 'status' => 'COMPLETED']);

        $this->assertSame(['P-2' => 5800.0], $this->pending()); // The older bill is settled by the return.
        $this->assertSame(5800.0, $this->ledger());
        $this->getJson('/api/supplier-payments/dashboard-summary')->assertOk()->assertJsonPath('data.totalPayables', 5800)->assertJsonPath('data.pendingPayments', 1);
        $this->getJson("/api/supplier-payments/pending/direct/{$new->id}/details")->assertOk()->assertJsonPath('data.invoice.returned', 100)->assertJsonPath('data.invoice.balance', 5800);

        $pay = fn (float $amount) => $this->postJson('/api/supplier-payments', ['supplier_id' => $this->supplier, 'amount' => $amount, 'payment_mode' => 'CASH',
            'allocations' => [['invoice_type' => 'direct', 'id' => $new->id, 'amount' => $amount]]]);
        $pay(5900)->assertUnprocessable()->assertJsonValidationErrors('allocations');
        $pay(5800)->assertCreated();
        $this->assertSame([], $this->pending());
        $this->assertSame(0.0, $this->ledger());
        $this->assertEquals(0, $old->fresh()->paid_amount);
    }

    public function test_the_filters_of_the_page_narrow_the_list_and_its_total(): void
    {
        $city = DB::table('system_configurations')->insertGetId(['key' => 'city', 'value' => 'Surat', 'store_id' => $this->store, 'created_at' => now(), 'updated_at' => now()]);
        $other = DB::table('suppliers')->insertGetId(['name' => 'TEMP Surat', 'code' => 'TEMP-SUR', 'phone' => '9000000003', 'city' => (string) $city, 'store_id' => $this->store, 'created_at' => now(), 'updated_at' => now()]);
        $this->purchase('P-1', '2026-11-05', 100);
        $this->purchase('P-2', '2026-12-05', 200);
        $this->purchase('P-3', '2026-12-06', 400, ['supplier_id' => $other]);
        $total = fn (string $filter) => $this->getJson("/api/supplier-payments/pending?$filter")->assertOk()->json('totalPayable');

        $this->assertEquals([700, 600, 100, 0, 400, 700], [$total(''), $total('from_date=2026-12-01'), $total('to_date=2026-11-30'), $total('from_date=2027-01-01'),
            $total("city_id=$city"), $total("company_id={$this->store}")]);
        DB::table('suppliers')->where('id', $other)->update(['city' => 'surat']); // Older suppliers keep the name.
        $this->assertEquals([400, 0], [$total("city_id=$city"), $total('city_id=999999')]);
    }

    public function test_a_temporary_purchase_waits_for_completion_and_one_already_booked_stays(): void
    {
        $credit = fn () => (float) $this->getJson('/api/gst/gstr3b?month=2026-12')->assertOk()->json('data.itc.net.cgst');
        $draft = $this->purchase('P-1', '2026-12-01', 1050, ['tax_amount' => 50, 'invoice_workflow_status' => 'temporary']);
        LedgerPoster::post('direct_purchase', $draft->id);
        $this->assertSame([[], 0.0, 0.0], [$this->pending(), $this->ledger(), $credit()]);

        $draft->update(['invoice_workflow_status' => 'invoice_completed']);
        $this->assertSame([['P-1' => 1050.0], 1050.0, 25.0], [$this->pending(), $this->ledger(), $credit()]);
        $this->assertSame('2026-12-01', substr((string) DB::table('vouchers')->where('source_type', 'direct_purchase')->value('voucher_date'), 0, 10));

        // Booked before the rule: posting it again keeps it.
        DB::table('direct_purchases')->where('id', $draft->id)->update(['invoice_workflow_status' => 'temporary']);
        LedgerPoster::post('direct_purchase', $draft->id);
        $this->assertSame([['P-1' => 1050.0], 1050.0, 25.0], [$this->pending(), $this->ledger(), $credit()]);
    }

    public function test_the_due_date_of_a_purchase_decides_when_it_is_overdue(): void
    {
        $this->purchase('LONG', '2026-09-01', 100, ['credit_days' => 180, 'due_date' => '2027-02-28']); // Old, not due yet.
        $this->purchase('LATE', '2026-12-01', 200, ['credit_days' => 7, 'due_date' => '2026-12-08']);
        $this->purchase('SOON', '2026-12-01', 300, ['credit_days' => 24]); // Credit days only: 25 December.
        $this->purchase('OLD', '2026-10-31', 400); // No terms: overdue after 30 days, "due soon" on the bell until 90.

        $rows = collect($this->getJson('/api/supplier-payments/pending?limit=50')->assertOk()->json('data'))->keyBy('invoice_no');
        $this->assertSame(['LATE', 'OLD'], $rows->where('overdue', true)->keys()->sort()->values()->all());
        $this->assertSame(['2027-02-28', '2026-12-25', null], [$rows['LONG']['due_date'], $rows['SOON']['due_date'], $rows['OLD']['due_date']]);
        $this->getJson('/api/supplier-payments/dashboard-summary')->assertOk()->assertJsonPath('data.overduePayables', 600);

        $this->getJson('/api/notifications')->assertOk();
        $alerts = DB::table('app_notifications')->where('reference_type', 'SUPPLIER_BILL')->orderBy('message')->pluck('type', 'message')->all();
        $this->assertSame(['S-LATE (TEMP Mill) was due on 08 Dec 2026 and is still unpaid.' => 'SUPPLIER_PAYMENT_OVERDUE',
            'S-OLD (TEMP Mill) is 50 days old and unpaid.' => 'SUPPLIER_PAYMENT_DUE_SOON',
            'S-SOON (TEMP Mill) is due on 25 Dec 2026.' => 'SUPPLIER_PAYMENT_DUE_SOON'], $alerts);
    }

    public function test_money_paid_for_a_deleted_purchase_pays_the_next_bill(): void
    {
        $gone = $this->purchase('P-1', '2026-12-01', 420);
        $this->purchase('P-2', '2026-12-10', 1000);
        $this->postJson('/api/supplier-payments', ['supplier_id' => $this->supplier, 'amount' => 420, 'payment_mode' => 'CASH',
            'allocations' => [['invoice_type' => 'direct', 'id' => $gone->id, 'amount' => 420]]])->assertCreated();
        $this->assertSame(['P-2' => 1000.0], $this->pending());

        $gone->delete();

        $this->assertSame(['P-2' => 580.0], $this->pending());
        $this->assertSame(580.0, $this->ledger());
    }
}
