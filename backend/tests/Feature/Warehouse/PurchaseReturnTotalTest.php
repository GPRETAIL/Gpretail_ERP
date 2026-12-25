<?php

namespace Tests\Feature\Warehouse;

use App\Models\Agent;
use App\Models\Tax;
use App\Models\Transport;
use App\Services\Accounting\LedgerPoster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** A purchase return keeps the total the page shows and every field typed on it; the ledger follows the same total. */
class PurchaseReturnTotalTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($this->fixture['user']);
        $this->supplierId = $this->postJson('/api/suppliers', ['name' => 'Return Mill', 'code' => 'RET-MILL'])->assertCreated()->json('data.id');
    }

    /** The way PurchaseReturnEntry.jsx sends it. */
    private function payload(array $header = [], array $line = []): array
    {
        return [...['type' => 'Return-Debit Note', 'returnDate' => '2026-12-20', 'packingPrice' => 0, 'companyId' => $this->fixture['store']->id,
            'supplierId' => $this->supplierId, 'remarks' => 'Damaged'], ...$header,
            'items' => [['product_id' => $this->fixture['items'][0]['productId'], 'variant_id' => $this->fixture['items'][0]['variantId'], 'returnQty' => 2, 'quantity' => 2, 'rate' => 500, 'discountPerc' => 0, 'taxPerc' => 0, ...$line]]];
    }

    public function test_total_holds_discount_gst_and_packing_and_the_ledger_follows_it(): void
    {
        $tax = Tax::create(['name' => 'GST 5%', 'rate' => 5, 'store_id' => $this->fixture['store']->id]);
        $before = (float) DB::table('stocks')->where('product_id', $this->fixture['items'][0]['productId'])->sum('quantity');

        // Goods 1000, less 10% = 900, GST 45, packing 100 and its GST 5: 1050.
        $saved = $this->postJson('/api/purchase-returns', $this->payload(['packingPrice' => 100, 'taxId' => $tax->id], ['discountPerc' => 10, 'taxPerc' => 5, 'taxAmount' => 45]))
            ->assertCreated()->json('data');

        $this->assertEquals([1000, 100, 100, 5, 50, 1050], array_map(floatval(...), [$saved['subtotal'], $saved['discount_amount'], $saved['packing_price'],
            $saved['packing_tax_amount'], $saved['tax_amount'], $saved['total_amount']]));
        $this->assertEquals([10, 100, 5, 45, 945], array_map(floatval(...), [$saved['items'][0]['discount_perc'], $saved['items'][0]['discount_amount'],
            $saved['items'][0]['tax_perc'], $saved['items'][0]['tax_amount'], $saved['items'][0]['total']]));
        $this->assertEquals($before - 2, (float) DB::table('stocks')->where('product_id', $this->fixture['items'][0]['productId'])->sum('quantity'));

        // Posted by hand: a test's transaction never commits, so the automatic posting waits.
        LedgerPoster::post('purchase_return', $saved['id']);
        $lines = DB::table('voucher_lines')->join('vouchers', 'vouchers.id', '=', 'voucher_lines.voucher_id')
            ->where(['source_type' => 'purchase_return', 'source_id' => $saved['id']])->get(['debit', 'credit']);
        $this->assertEquals(1050, $lines->sum('debit'), 'The supplier owes the whole return.');
        $this->assertEquals([25, 25, 1000], $lines->pluck('credit')->map(floatval(...))->filter()->sort()->values()->all());
    }

    public function test_gst_is_worked_out_when_only_the_percent_is_sent_and_is_0_not_empty_without_gst(): void
    {
        $id = $this->postJson('/api/purchase-returns', $this->payload([], ['taxPerc' => 12]))->assertCreated()->json('data.id');
        $this->assertEquals([120, 1120], array_map(floatval(...), array_values((array) DB::table('purchase_returns')->where('id', $id)->first(['tax_amount', 'total_amount']))));

        $id = $this->postJson('/api/purchase-returns', $this->payload())->assertCreated()->json('data.id');
        $row = DB::table('purchase_returns')->where('id', $id)->first();
        $this->assertNotNull($row->tax_amount, 'An empty tax_amount marks an older return.');
        $this->assertEquals([0, 1000], [(float) $row->tax_amount, (float) $row->total_amount]);
    }

    public function test_every_field_of_the_form_is_saved_and_shown_in_the_list(): void
    {
        $store = $this->fixture['store'];
        $transport = Transport::create(['name' => 'KPN', 'store_id' => $store->id]);
        $agent = Agent::create(['name' => 'Ravi', 'store_id' => $store->id]);
        $id = $this->postJson('/api/purchase-returns', $this->payload(['mode' => 'supplier', 'stockLocation' => 'Godown 2', 'shipToCompanyId' => $store->id,
            'agentId' => $agent->id, 'transportId' => $transport->id, 'lrNo' => 'LR-77', 'lrDate' => '2026-12-19']))->assertCreated()->json('data.id');

        $row = collect($this->getJson('/api/purchase-returns')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame(['Return-Debit Note', 'supplier', 'Godown 2', 'LR-77', 'Damaged', $store->name, 'KPN', 'Ravi', $store->name],
            [$row['type'], $row['mode'], $row['stock_location'], $row['lr_no'], $row['reason'], $row['ship_to']['name'], $row['transport']['name'], $row['agent']['name'], $row['store']['name']]);
        $this->assertStringStartsWith('2026-12-19', $row['lr_date']);
        $this->assertSame('KPN', $this->getJson("/api/purchase-returns/$id")->assertOk()->json('data.transport.name'));
        $this->getJson('/api/purchase-returns/grouped?group_by=supplier')->assertOk()->assertJsonPath('data.0.row_count', 1);

        // The column chosen beside the search box is the one searched.
        $found = fn (string $field, string $text) => count($this->getJson("/api/purchase-returns?field=$field&search=".urlencode($text))->assertOk()->json('data'));
        $this->assertSame([1, 0, 1, 0, 1, 0, 1], [$found('transport', 'kpn'), $found('supplier', 'kpn'), $found('return_date', '20-12-2026'), $found('return_date', '21-12-2026'),
            $found('total_qty', '2'), $found('total_qty', '3'), $found('all', 'kpn')]);
    }

    public function test_amounts_that_cannot_be_are_refused(): void
    {
        $this->postJson('/api/purchase-returns', $this->payload(['packingPrice' => -5]))->assertUnprocessable();
        $this->postJson('/api/purchase-returns', $this->payload([], ['discountPerc' => 120]))->assertUnprocessable();
        $this->postJson('/api/purchase-returns', $this->payload([], ['taxAmount' => -1]))->assertUnprocessable();
        $this->assertSame(0, DB::table('purchase_returns')->count());
    }
}
