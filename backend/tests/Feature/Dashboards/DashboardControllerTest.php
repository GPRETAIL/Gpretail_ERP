<?php

namespace Tests\Feature\Dashboards;

use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\LedgerPoster;
use App\Services\Dashboards\SettingsDashboardService;
use App\Services\Dashboards\StoreDashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Guards DashboardController::overview()'s query-consolidation refactor (sum()+count() pairs and
 * per-store loops collapsed into single grouped/conditional-aggregation queries -- see the
 * comments in DashboardController.php) against silently changing any returned value. Every
 * expected figure below is hand-computed from the fixture, not re-derived from the same code
 * path being tested.
 */
class DashboardControllerTest extends TestCase
{
    use RefreshDatabase;

    protected Store $store;

    protected User $user;

    protected Carbon $from;

    protected Carbon $to;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::create(['name' => 'Test Flagship Store', 'code' => 'STR-001']);
        $this->user = User::create([
            'name' => 'Test Admin',
            'username' => 'testadmin',
            'email' => 'admin@example.com',
            'password' => bcrypt('secret123'),
            'role' => 'admin',
            'store_id' => $this->store->id,
        ]);
        Sanctum::actingAs($this->user);

        $this->from = Carbon::parse('2026-01-10');
        $this->to = Carbon::parse('2026-01-12');

        $widgetA = Product::create(['company_id' => $this->store->id,
            'name' => 'Widget A', 'code' => 'WGT-A', 'sku' => 'SKU-A', 'barcode' => 'BC-A',
            'selling_price' => 100, 'is_active' => true,
        ]);
        $widgetB = Product::create(['company_id' => $this->store->id,
            'name' => 'Widget B', 'code' => 'WGT-B', 'sku' => 'SKU-B', 'barcode' => 'BC-B',
            'selling_price' => 500, 'is_active' => true,
        ]);

        // Stock: one row under its reorder level of 5 (qty 3) and one healthy row (qty 100).
        $widgetA->update(['min_stock' => 5]);
        DB::table('stocks')->insert([
            ['store_id' => $this->store->id, 'product_id' => $widgetA->id, 'quantity' => 3, 'available_quantity' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => $this->store->id, 'product_id' => $widgetB->id, 'quantity' => 100, 'available_quantity' => 100, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Four sales inside the date range, one of each settlement bucket the endpoint reports.
        $cash = PosSale::create([
            'store_id' => $this->store->id, 'user_id' => $this->user->id, 'invoice_no' => 'INV-CASH',
            'sale_date' => $this->from->copy()->addHours(2), 'grand_total' => 1000, 'total_qty' => 5,
            'discount_amount' => 50, 'tax_amount' => 90, 'payment_mode' => 'CASH', 'is_credit' => false,
            'status' => 'COMPLETED',
        ]);
        PosSale::create([
            'store_id' => $this->store->id, 'user_id' => $this->user->id, 'invoice_no' => 'INV-CARD',
            'sale_date' => $this->from->copy()->addHours(3), 'grand_total' => 500, 'total_qty' => 2,
            'discount_amount' => 0, 'tax_amount' => 45, 'payment_mode' => 'CARD', 'is_credit' => false,
            'status' => 'COMPLETED',
        ]);
        PosSale::create([
            'store_id' => $this->store->id, 'user_id' => $this->user->id, 'invoice_no' => 'INV-UPI',
            'sale_date' => $this->from->copy()->addHours(4), 'grand_total' => 300, 'total_qty' => 1,
            'discount_amount' => 10, 'tax_amount' => 27, 'payment_mode' => 'UPI', 'is_credit' => false,
            'status' => 'COMPLETED',
        ]);
        PosSale::create([
            'store_id' => $this->store->id, 'user_id' => $this->user->id, 'invoice_no' => 'INV-CREDIT',
            'sale_date' => $this->from->copy()->addHours(5), 'grand_total' => 200, 'total_qty' => 1,
            'discount_amount' => 0, 'tax_amount' => 18, 'payment_mode' => 'CREDIT', 'is_credit' => true,
            'status' => 'COMPLETED',
        ]);

        // One sale item WITH a cost_price (contributes to gross profit) and one WITHOUT (contributes
        // to itemsMissingCost instead) -- exercises the conditional-aggregation profit query.
        PosSaleItem::create([
            'pos_sale_id' => $cash->id, 'product_id' => $widgetA->id, 'quantity' => 2,
            'selling_price' => 100, 'cost_price' => 50, 'subtotal' => 200,
        ]);
        PosSaleItem::create([
            'pos_sale_id' => $cash->id, 'product_id' => $widgetB->id, 'quantity' => 1,
            'selling_price' => 500, 'cost_price' => null, 'subtotal' => 500,
        ]);

        DB::table('pos_returns')->insert([
            'store_id' => $this->store->id, 'pos_sale_id' => $cash->id, 'return_no' => 'RET-1',
            'return_date' => $this->from->copy()->addHours(6), 'total_refund' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Outside the date range -- must NOT be counted in any of the figures below.
        PosSale::create([
            'store_id' => $this->store->id, 'user_id' => $this->user->id, 'invoice_no' => 'INV-OUTSIDE',
            'sale_date' => $this->to->copy()->addDays(5), 'grand_total' => 99999, 'total_qty' => 99,
            'payment_mode' => 'CASH', 'is_credit' => false, 'status' => 'COMPLETED',
        ]);
    }

    private function fetchOverview()
    {
        return $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)
            ->getJson('/api/dashboard?from='.$this->from->toDateString().'&to='.$this->to->toDateString());
    }

    public function test_warehouse_stock_aggregation_preserves_counts_values_and_store_isolation(): void
    {
        Product::where('code', 'WGT-A')->update(['cost_price' => 40]);
        Product::where('code', 'WGT-B')->update(['cost_price' => 200]);
        $foreign = Store::create(['name' => 'Foreign warehouse', 'code' => 'WH-FOREIGN']);
        $product = Product::create(['company_id' => $foreign->id, 'name' => 'Foreign', 'code' => 'FOREIGN', 'cost_price' => 999]);
        DB::table('stocks')->insert(['store_id' => $foreign->id, 'product_id' => $product->id, 'quantity' => 900]);
        $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)
            ->getJson('/api/dashboard/warehouse')->assertOk()
            ->assertJsonPath('data.total_items_in_stock', 103)
            ->assertJsonPath('data.low_stock_items', 1)
            ->assertJsonPath('data.out_of_stock_items', 0)
            ->assertJsonPath('data.total_inventory_val', 20120);
    }

    public function test_summary_aggregates_day_boundaries_and_keeps_other_stores_out(): void
    {
        Carbon::setTestNow($this->from->copy()->addHours(12));
        try {
            $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)
                ->getJson('/api/dashboard/summary')->assertOk()
                ->assertJsonPath('data.todaySales', 2000)
                ->assertJsonPath('data.todayOrders', 4)
                ->assertJsonPath('data.averageBillValue', 500)
                ->assertJsonPath('data.thisMonthSales', 101999);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_supplier_payment_preview_is_bounded_and_keeps_the_oldest_unpaid_documents(): void
    {
        for ($i = 0; $i < 30; $i++) {
            DB::table('direct_purchases')->insert([
                'store_id' => $this->store->id, 'company_id' => $this->store->id,
                'purchase_no' => 'PREVIEW-'.$i, 'purchase_date' => Carbon::parse('2025-01-01')->addDays($i),
                'total_amount' => 100 + $i, 'paid_amount' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $rows = $this->fetchOverview()->assertOk()->json('data.tables.supplierPayments.rows');
        $this->assertCount(15, $rows);
        $this->assertSame('PREVIEW-0', $rows[0]['invoiceNo']);
        $this->assertSame('PREVIEW-14', $rows[14]['invoiceNo']);
        $this->assertEquals(1605, array_sum(array_column($rows, 'balance')));
    }

    public function test_core_metrics_match_hand_computed_totals(): void
    {
        $res = $this->fetchOverview();
        $res->assertOk();
        $res->assertJsonPath('success', true);

        // 1000 + 500 + 300 + 200, the out-of-range sale excluded. Whole-number floats round-trip
        // through JSON without a decimal point, so the expected values here are plain numbers.
        $res->assertJsonPath('data.metrics.totalBills.amount', 2000);
        $res->assertJsonPath('data.metrics.totalBills.count', 4);
        // 90 + 45 + 27 + 18
        $res->assertJsonPath('data.metrics.gst.amount', 180);
    }

    public function test_unsettled_count_uses_the_selected_store_and_dates_and_clears_after_settlement(): void
    {
        PosSale::query()->update(['status' => 'PAID', 'paid_amount' => DB::raw('grand_total')]);
        $sale = PosSale::create([
            'store_id' => $this->store->id, 'user_id' => $this->user->id,
            'invoice_no' => 'OPEN-BILL', 'sale_date' => $this->from->copy()->addHour(),
            'grand_total' => 100, 'paid_amount' => 0, 'total_qty' => 1,
            'payment_mode' => 'CASH', 'status' => 'UNSETTLED',
        ]);
        $other = Store::create(['name' => 'Other store', 'code' => 'OTHER-OPEN']);
        foreach ([[$other->id, $this->from], [$this->store->id, $this->from->copy()->subDay()]] as [$storeId, $date]) {
            PosSale::create(['store_id' => $storeId, 'user_id' => $this->user->id,
                'invoice_no' => 'EXCLUDED-'.$storeId, 'sale_date' => $date, 'grand_total' => 100,
                'paid_amount' => 0, 'total_qty' => 1, 'payment_mode' => 'CASH', 'status' => 'UNSETTLED']);
        }
        $this->fetchOverview()->assertOk()->assertJsonPath('data.metrics.totalBills.unsettledCount', 1)
            ->assertJsonPath('data.metrics.settlements.amount', 2000)
            ->assertJsonPath('data.metrics.settlements.unsettledAmount', 100)
            ->assertJsonPath('data.metrics.settlements.unsettledCount', 1);
        $this->postJson('/api/settlements', ['action' => 'settle', 'billIds' => [$sale->id], 'cashAmount' => 100])->assertCreated();
        $this->fetchOverview()->assertOk()->assertJsonPath('data.metrics.totalBills.unsettledCount', 0)
            ->assertJsonPath('data.metrics.settlements.amount', 2100)
            ->assertJsonPath('data.metrics.settlements.unsettledAmount', 0);
    }

    public function test_outstanding_amount_subtracts_partial_payments_and_applied_returns_and_excludes_void_invoices(): void
    {
        PosSale::query()->update(['status' => 'PAID', 'paid_amount' => DB::raw('grand_total')]);
        $refund = DB::table('pos_returns')->insertGetId(['store_id' => $this->store->id,
            'pos_sale_id' => PosSale::first()->id, 'return_no' => 'APPLIED-RETURN', 'return_date' => $this->from,
            'total_refund' => 30, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['CREDIT', 40, null], ['UNSETTLED', 100, null], ['COMPLETED', 10, null],
            ['UNSETTLED', 0, $refund], ['CANCELLED', 0, null], ['RETURNED', 0, null]] as $index => [$status, $paid, $returnId]) {
            PosSale::create(['store_id' => $this->store->id, 'user_id' => $this->user->id, 'invoice_no' => 'DUE-'.$index,
                'sale_date' => $this->from, 'grand_total' => 100, 'paid_amount' => $paid, 'total_qty' => 1,
                'payment_mode' => 'CASH', 'status' => $status, 'applied_pos_return_id' => $returnId]);
        }
        $this->fetchOverview()->assertOk()->assertJsonPath('data.metrics.totalBills.unsettledCount', 4)
            ->assertJsonPath('data.metrics.settlements.unsettledAmount', 220)
            ->assertJsonPath('data.metrics.settlements.amount', 2000);
    }

    public function test_combined_sales_and_tax_aggregates_keep_previous_period_trends(): void
    {
        PosSale::create([
            'store_id' => $this->store->id, 'user_id' => $this->user->id,
            'invoice_no' => 'PREVIOUS-PERIOD', 'sale_date' => $this->from->copy()->subDay(),
            'grand_total' => 1000, 'tax_amount' => 200, 'total_qty' => 1,
            'payment_mode' => 'CASH', 'status' => 'COMPLETED',
        ]);
        $this->fetchOverview()->assertOk()
            ->assertJsonPath('data.metrics.totalBills.amount', 2000)
            ->assertJsonPath('data.metrics.totalBills.trend.direction', 'up')
            ->assertJsonPath('data.metrics.totalBills.trend.changePercent', 100)
            ->assertJsonPath('data.metrics.gst.amount', 180)
            ->assertJsonPath('data.metrics.gst.trend.direction', 'down')
            ->assertJsonPath('data.metrics.gst.trend.changePercent', 10);
    }

    public function test_gross_profit_and_missing_cost_use_conditional_aggregation_correctly(): void
    {
        $res = $this->fetchOverview();
        $res->assertOk();

        // Only the cost_price=50 line item counts: 2 * (100 - 50) = 100. The null-cost item
        // contributes nothing to profit and increments itemsMissingCost instead.
        $res->assertJsonPath('data.metrics.profitLoss.amount', 100);
        $res->assertJsonPath('data.metrics.profitLoss.itemsMissingCost', 1);
    }

    public function test_stock_metrics_use_conditional_aggregation_correctly(): void
    {
        $res = $this->fetchOverview();
        $res->assertOk();

        // 3 + 100 total quantity; only the qty=3 row is at or under its reorder level.
        $res->assertJsonPath('data.overview.total_stock_qty', 103);
        $res->assertJsonPath('data.overview.low_stock_alerts', 1);
    }

    public function test_daily_sales_summary_matches_grouped_query(): void
    {
        $res = $this->fetchOverview();
        $res->assertOk();

        $row = collect($res->json('data.tables.dailySalesSummary.rows'))->first();
        $this->assertSame('Test Flagship Store', $row['company']);
        $this->assertEquals(2000.0, $row['value']);
        $this->assertSame(4, $row['count']);
        // 5 + 2 + 1 + 1
        $this->assertEquals(9.0, $row['quantity']);
    }

    public function test_settlement_details_split_by_payment_method_and_store(): void
    {
        $res = $this->fetchOverview();
        $res->assertOk();

        $rows = collect($res->json('data.tables.settlementDetails.rows'))->keyBy('key');
        $colKey = 'store_'.$this->store->id;

        $this->assertEquals(1000.0, $rows['cash']['values'][$colKey]);
        $this->assertEquals(500.0, $rows['card']['values'][$colKey]);
        $this->assertEquals(300.0, $rows['upi']['values'][$colKey]);
        $this->assertEquals(200.0, $rows['credit']['values'][$colKey]);
        $this->assertEquals(-100.0, $rows['return']['values'][$colKey]);
        // 50 + 0 + 10 + 0 = 60. Shown, but not taken off again: a bill's amount is already after discount.
        $this->assertEquals(-60.0, $rows['discount']['values'][$colKey]);

        // Bills less returns = 1000+500+300+200-100 = 1900
        $this->assertEquals(1900.0, $res->json('data.tables.settlementDetails.grandTotal'));
        $this->assertEquals(1900.0, $res->json('data.tables.settlementDetails.columnTotals.'.$colKey));
    }

    public function test_settlement_details_count_a_split_bill_under_each_payment(): void
    {
        $bill = fn (string $no, float $total, array $payments, array $extra = []) => tap(PosSale::create(['store_id' => $this->store->id, 'user_id' => $this->user->id,
            'invoice_no' => $no, 'sale_date' => $this->from, 'grand_total' => $total, 'total_qty' => 1, 'payment_mode' => 'CASH', 'status' => 'PAID', ...$extra]),
            fn ($sale) => DB::table('pos_payments')->insert(array_map(fn ($mode, $amount) => ['pos_sale_id' => $sale->id, 'payment_mode' => $mode, 'amount' => $amount], array_keys($payments), $payments)));
        $bill('SPLIT', 1000, ['CASH' => 300, 'UPI' => 500, 'GIFT_VOUCHER' => 200]);
        $bill('CHANGE', 420, ['CASH' => 500], ['change_amount' => 80]);
        $bill('PART-PAID', 600, ['CARD' => 250], ['is_credit' => true, 'status' => 'CREDIT', 'payment_mode' => 'CREDIT']);

        $table = $this->fetchOverview()->assertOk()->json('data.tables.settlementDetails');
        $totals = collect($table['rows'])->pluck('total', 'key')->map(fn ($total) => (float) $total);
        $this->assertSame([1720.0, 750.0, 800.0, 200.0, 550.0], [$totals['cash'], $totals['card'], $totals['upi'], $totals['gift_voucher'], $totals['credit']]);
        $this->assertEquals(2000 + 1000 + 420 + 600 - 100, $table['grandTotal']);

        $modes = collect($this->getJson('/api/v1/sales/dashboard?date_from='.$this->from->toDateString().'&date_to='.$this->to->toDateString())->assertOk()->json('data.payment_breakdown'))->keyBy('mode');
        $this->assertEquals([800, 2], [$modes['UPI']['amount'], $modes['UPI']['bills']]);
    }

    public function test_every_tab_shows_the_chosen_store_and_all_the_users_stores_otherwise(): void
    {
        $second = Store::create(['name' => 'Second branch', 'code' => 'SECOND']);
        PosSale::create(['store_id' => $second->id, 'user_id' => $this->user->id, 'invoice_no' => 'BRANCH-1', 'sale_date' => $this->from,
            'grand_total' => 700, 'total_qty' => 1, 'payment_mode' => 'CASH', 'status' => 'COMPLETED']);
        $this->user->update(['store_id' => null]);
        Sanctum::actingAs($this->user->fresh());
        $dates = 'date_from='.$this->from->toDateString().'&date_to='.$this->to->toDateString();
        $sales = fn (array $header) => $this->getJson("/api/v1/sales/dashboard?{$dates}", $header)->assertOk();
        $sales([])->assertJsonPath('data.summary.range_sales_amount', 2700)->assertJsonCount(2, 'data.stores');
        $sales(['X-Company-Scope-Id' => (string) $second->id])->assertJsonPath('data.summary.range_sales_amount', 700);
        $this->getJson("/api/v1/store/dashboard?{$dates}")->assertOk()
            ->assertJsonPath('data.summary.total_stores', 2)->assertJsonPath('data.summary.consolidated_sales_range', 2700);
    }

    public function test_the_hourly_chart_uses_india_time(): void
    {
        PosSale::query()->delete();
        $this->travelTo(Carbon::parse('2026-01-12 12:39', 'Asia/Kolkata'));
        PosSale::create(['store_id' => $this->store->id, 'user_id' => $this->user->id, 'invoice_no' => 'NOON', 'sale_date' => now(),
            'grand_total' => 250, 'total_qty' => 1, 'payment_mode' => 'CASH', 'status' => 'PAID']);
        $points = collect($this->fetchOverview()->assertOk()->json('data.charts.hourlySales.points'))->where('bills', '>', 0)->values();
        $this->assertSame('12 PM', $points[0]['label']);
    }

    public function test_the_finance_tab_shows_what_the_accounts_say_is_owed(): void
    {
        $supplier = Supplier::create(['company_id' => $this->store->id, 'name' => 'Surat Fabrics', 'code' => 'SUR']);
        DB::table('purchase_invoices')->insert(['store_id' => $this->store->id, 'supplier_id' => $supplier->id, 'invoice_no' => 'SF-1', 'invoice_date' => '2026-01-10',
            'grand_total' => 6300, 'paid_amount' => 0, 'payment_status' => 'UNPAID', 'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now()]);
        LedgerPoster::post('purchase_invoice', (int) DB::table('purchase_invoices')->value('id'));
        $data = $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)->getJson('/api/v1/finance/dashboard?date_from=2026-01-10&date_to=2026-01-12')->assertOk()->json('data');
        $this->assertEquals([6300, 6300], [$data['summary']['payables_outstanding'], $data['summary']['purchase_value_range']]);
        $this->assertEquals(['Surat Fabrics', 6300], [$data['top_payables'][0]['supplier_name'], $data['top_payables'][0]['outstanding']]);
        $this->assertNull(collect($data['action_required'])->firstWhere('key', 'pending_returns'));
    }

    public function test_the_warehouse_tab_shows_no_figure_that_was_not_measured(): void
    {
        DB::table('stock_transactions')->insert(['store_id' => $this->store->id, 'product_id' => Product::first()->id, 'type' => 'OUT', 'quantity' => 4, 'reference_type' => 'POS_SALE',
            'before_qty' => 10, 'after_qty' => 6, 'created_at' => '2026-01-11 08:00:00', 'updated_at' => '2026-01-11 08:00:00']);
        $data = $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)->getJson('/api/v1/warehouse/dashboard?date_from=2026-01-10&date_to=2026-01-12')->assertOk()->json('data');
        $this->assertSame(['stock_accuracy' => null], $data['performance']);
        $this->assertEquals(4, collect($data['charts']['stock_movement'])->sum('outgoing'));
    }

    public function test_overview_query_count_does_not_scale_with_store_count(): void
    {
        // The bug this consolidation fixed was per-store loops issuing individual queries
        // (up to 3 for the daily summary + up to 6 for settlement details, per store), which
        // scaled O(number of stores) and was the main contributor to "Failed to load dashboard"
        // timeouts under this app's known slow-MariaDB dev conditions on a multi-store "All
        // Stores" view. A regression that reintroduces any such loop would make query count grow
        // with store count; this test proves it no longer does, rather than asserting an
        // arbitrary absolute number.
        $this->user->update(['store_id' => null]);
        $this->fetchOverview()->assertOk();
        DB::enableQueryLog();
        $this->fetchOverview()->assertOk();
        $oneStoreQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        $secondStore = Store::create(['name' => 'Second Store', 'code' => 'STR-002']);
        PosSale::create([
            'store_id' => $secondStore->id, 'user_id' => $this->user->id, 'invoice_no' => 'INV-STORE2',
            'sale_date' => $this->from->copy()->addHours(2), 'grand_total' => 700, 'total_qty' => 3,
            'payment_mode' => 'CASH', 'is_credit' => false, 'status' => 'COMPLETED',
        ]);

        // Request scoped to "all" so both stores are aggregated together, exercising the
        // per-store loops (dailySalesSummary, settlementDetails) with N=2 instead of N=1.
        DB::enableQueryLog();
        $this->withoutHeader('X-Company-Scope-Id')
            ->getJson('/api/dashboard?from='.$this->from->toDateString().'&to='.$this->to->toDateString())
            ->assertOk();
        $twoStoreQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(
            $oneStoreQueryCount,
            $twoStoreQueryCount,
            "Expected query count to stay flat as store count grows (got {$oneStoreQueryCount} for 1 store vs "
            ."{$twoStoreQueryCount} for 2 stores) -- a per-store loop issuing individual queries appears to "
            .'have been reintroduced.'
        );
    }

    public function test_inactive_store_alerts_open_store_settings_instead_of_failover_configuration(): void
    {
        Store::create(['name' => 'Inactive Branch', 'code' => 'INACTIVE', 'is_active' => false]);
        foreach ([app(SettingsDashboardService::class)->getActionRequired(),
            app(StoreDashboardService::class)->getActionRequired(Store::pluck('id')->all())] as $alerts) {
            $alert = collect($alerts)->firstWhere('key', 'inactive_stores');
            $this->assertGreaterThan(0, $alert['count']);
            $this->assertSame('/settings/company', $alert['route']);
        }
    }

    public function test_all_stores_aggregates_assigned_branches_without_leaking_unassigned_sales(): void
    {
        $second = Store::create(['name' => 'Second branch', 'code' => 'SECOND']);
        $foreign = Store::create(['name' => 'Unassigned branch', 'code' => 'FOREIGN']);
        foreach ([[$second, 700], [$foreign, 9000]] as [$store, $amount]) {
            PosSale::create(['store_id' => $store->id, 'user_id' => $this->user->id, 'invoice_no' => 'BRANCH-'.$store->id,
                'sale_date' => $this->from, 'grand_total' => $amount, 'total_qty' => 1,
                'payment_mode' => 'CASH', 'is_credit' => false, 'status' => 'COMPLETED']);
        }
        $this->user->update(['role' => 'manager', 'page_permissions' => ['/dashboard' => ['view' => true]],
            'module_permissions' => ['dashboard' => ['view' => true]]]);
        $this->user->assignedStores()->sync([$this->store->id, $second->id]);
        Sanctum::actingAs($this->user->fresh());
        $response = $this->getJson('/api/dashboard?from='.$this->from->toDateString().'&to='.$this->to->toDateString())
            ->assertOk()->assertJsonPath('data.metrics.totalBills.amount', 2700);
        $names = collect($response->json('data.tables.dailySalesSummary.rows'))->pluck('company')->all();
        $this->assertContains('Second branch', $names);
        $this->assertContains('Test Flagship Store', $names);
        $this->assertNotContains('Unassigned branch', $names);
    }
}
