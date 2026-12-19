<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The POS payment screen now shows the gift voucher, credit note and coupon box only when the store turns it on
 * (Sales Customisation, giftCreditRedeemVisible). A store that already has any of them, or gives coupons, would lose
 * the box on the day this ships, so it is switched on for them once. Every other store starts with the box hidden.
 */
return new class extends Migration
{
    public function up(): void
    {
        $withCredits = DB::table('gift_credits')->distinct()->pluck('store_id')->map(fn ($id) => (int) $id)->all();

        DB::table('stores')->select(['id', 'receipt_customization'])->orderBy('id')->each(function ($store) use ($withCredits) {
            $settings = is_string($store->receipt_customization) ? (json_decode($store->receipt_customization, true) ?: []) : [];
            if (array_key_exists('giftCreditRedeemVisible', $settings)) {
                return;
            }
            $givesCoupons = ($settings['couponRule']['enabled'] ?? false) === true;
            if (! in_array((int) $store->id, $withCredits, true) && ! $givesCoupons) {
                return;
            }
            $settings['giftCreditRedeemVisible'] = true;
            DB::table('stores')->where('id', $store->id)->update(['receipt_customization' => json_encode($settings)]);
        });
    }

    public function down(): void
    {
        // Nothing to undo: the setting stays where a store chose it.
    }
};
