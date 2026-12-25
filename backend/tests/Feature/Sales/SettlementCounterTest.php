<?php

namespace Tests\Feature\Sales;

use App\Models\PosSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Sales > Settlement: the money goes to the counter of the user who collects it, and the slip names that counter. */
class SettlementCounterTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_settlement_keeps_and_names_the_counter_that_collected_it(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $sale = PosSale::create(['store_id' => $fixture['store']->id, 'user_id' => $fixture['user']->id, 'invoice_no' => 'TEMP-SETTLE-1',
            'sale_date' => now(), 'grand_total' => 100, 'paid_amount' => 0, 'status' => 'UNSETTLED']);

        $slip = $this->postJson('/api/settlements', ['action' => 'settle', 'billIds' => [$sale->id], 'cashAmount' => 100])->assertCreated()->json('data');

        $this->assertSame('TEMP Performance Till', $slip['counter_name']);
        $this->assertDatabaseHas('settlements', ['id' => $slip['id'], 'counter_id' => $fixture['user']->counter_id, 'cash_total' => 100]);
    }

    public function test_lists_name_the_staff_member_without_the_rest_of_their_login_record(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $this->postJson('/api/sales-on-approval', ['items' => [['barcodeId' => $fixture['items'][0]['barcodeId'], 'qty' => 1, 'price' => 100]]])->assertCreated();
        $sale = PosSale::create(['store_id' => $fixture['store']->id, 'user_id' => $fixture['user']->id, 'invoice_no' => 'TEMP-SETTLE-2',
            'sale_date' => now(), 'grand_total' => 100, 'paid_amount' => 0, 'status' => 'UNSETTLED']);
        $name = ['id' => $fixture['user']->id, 'name' => $fixture['user']->name];

        $this->assertSame($name, $this->getJson('/api/settlements/unpaid-bills?status=open&all=true')->assertOk()->json('data.0.user'));
        $this->assertSame($name, $this->getJson('/api/sales-on-approval')->assertOk()->json('data.0.creator'));
        $this->postJson('/api/settlements', ['action' => 'settle', 'billIds' => [$sale->id], 'cashAmount' => 100])->assertCreated();
        $this->assertSame($name, $this->getJson('/api/settlements')->assertOk()->json('data.0.settler'));
    }
}
