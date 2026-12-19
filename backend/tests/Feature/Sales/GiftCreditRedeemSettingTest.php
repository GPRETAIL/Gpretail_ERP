<?php

namespace Tests\Feature\Sales;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Sales Customisation: whether the POS payment screen shows the gift voucher, credit note and coupon box. */
class GiftCreditRedeemSettingTest extends TestCase
{
    use RefreshDatabase;

    private int $store;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(1);
        $this->store = $fixture['store']->id;
        Sanctum::actingAs($fixture['user']);
    }

    private function save(array $body)
    {
        return $this->postJson('/api/sales-customization', ['companyId' => $this->store, 'settingsSection' => 'sales', ...$body]);
    }

    private function saved(): array
    {
        return $this->getJson('/api/sales-customization?company_id='.$this->store)->assertOk()->json('data');
    }

    public function test_a_store_that_never_set_it_has_no_value_and_so_the_box_stays_hidden(): void
    {
        $this->assertArrayNotHasKey('giftCreditRedeemVisible', $this->saved());
    }

    public function test_it_saves_on_and_off_without_touching_other_settings(): void
    {
        $this->save(['voucherExpiryDays' => 30, 'saleSaveAs' => 'paid_settled'])->assertOk();

        $this->save(['giftCreditRedeemVisible' => true])->assertOk()->assertJsonPath('data.giftCreditRedeemVisible', true);
        $saved = $this->saved();
        $this->assertTrue($saved['giftCreditRedeemVisible']);
        $this->assertSame(30, $saved['voucherExpiryDays']);
        $this->assertSame('paid_settled', $saved['saleSaveAs']);

        $this->save(['giftCreditRedeemVisible' => false])->assertOk();
        $saved = $this->saved();
        $this->assertFalse($saved['giftCreditRedeemVisible']);
        $this->assertSame(30, $saved['voucherExpiryDays']);
    }

    public function test_something_that_is_not_yes_or_no_keeps_what_is_saved(): void
    {
        $this->save(['giftCreditRedeemVisible' => true])->assertOk();
        $this->save(['giftCreditRedeemVisible' => 'maybe'])->assertOk();
        $this->assertTrue($this->saved()['giftCreditRedeemVisible']);
    }

    public function test_the_receipt_section_cannot_change_it(): void
    {
        $this->postJson('/api/sales-customization', ['companyId' => $this->store, 'settingsSection' => 'receipt', 'giftCreditRedeemVisible' => true])->assertOk();
        $this->assertArrayNotHasKey('giftCreditRedeemVisible', $this->saved());
    }

    public function test_stores_that_already_use_vouchers_or_coupons_keep_the_box_and_others_start_hidden(): void
    {
        $other = DB::table('stores')->insertGetId(['name' => 'Quiet store', 'code' => 'QUIET', 'created_at' => now(), 'updated_at' => now()]);
        $couponStore = DB::table('stores')->insertGetId(['name' => 'Coupon store', 'code' => 'CPN', 'created_at' => now(), 'updated_at' => now(),
            'receipt_customization' => json_encode(['couponRule' => ['enabled' => true]])]);
        $chosen = DB::table('stores')->insertGetId(['name' => 'Chose off', 'code' => 'OFF', 'created_at' => now(), 'updated_at' => now(),
            'receipt_customization' => json_encode(['giftCreditRedeemVisible' => false, 'couponRule' => ['enabled' => true]])]);
        DB::table('gift_credits')->insert([
            'store_id' => $this->store, 'number' => 'GV-1', 'kind' => 'GIFT_VOUCHER', 'issued_on' => now()->toDateString(),
            'original_amount' => 100, 'balance' => 100, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_11_29_100000_turn_on_gift_credit_redeem_for_stores_that_use_them.php'))->up();

        $flag = fn (int $id) => json_decode((string) DB::table('stores')->where('id', $id)->value('receipt_customization'), true)['giftCreditRedeemVisible'] ?? null;
        $this->assertTrue($flag($this->store), 'a store with vouchers keeps the box');
        $this->assertTrue($flag($couponStore), 'a store that gives coupons keeps the box');
        $this->assertNull($flag($other), 'a store with none starts hidden');
        $this->assertFalse($flag($chosen), 'a store that chose off stays off');
    }
}
