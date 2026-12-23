<?php

namespace Tests\Feature\Store;

use App\Models\Barcode;
use App\Models\PhysicalStock;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Size;
use App\Models\SizeGroup;
use App\Models\Stock;
use App\Models\Store;
use App\Models\StoreLocalNode;
use App\Models\User;
use App\Services\Inventory\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Count, review, approve, undo: counting never changes stock, and approval keeps every sale made meanwhile. */
class StockAuditTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private int $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = PosPerformanceFixture::create(3); // 1000 in stock of each item, pack labels TEMP-PERF-0001..3
        $this->store = $this->fixture['store']->id;
        DB::table('product_variants')->update(['cost_price' => 50]);
        $this->as('manager');
    }

    private function as(string $role, ?array $pages = null): User
    {
        $user = User::firstOrCreate(['username' => "audit-$role"], ['name' => ucfirst($role), 'email' => "$role@audit.test", 'password' => 'secret-pass',
            'role' => $role, 'store_id' => $this->store, 'is_active' => true, 'page_permissions' => $pages]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function start(array $more = []): int
    {
        return $this->postJson('/api/stock-audits', ['scope_type' => 'store', 'blind' => false, ...$more])->assertCreated()->json('data.id');
    }

    private function scan(int $audit, string $code, ?float $quantity = null, array $more = []): TestResponse
    {
        return $this->postJson("/api/stock-audits/$audit/count", ['code' => $code, 'client_key' => (string) Str::uuid(), ...($quantity === null ? [] : ['quantity' => $quantity]), ...$more]);
    }

    private function sell(int $item, float $quantity): void
    {
        app(StockService::class)->adjust($this->store, $this->fixture['items'][$item]['productId'], $this->fixture['items'][$item]['variantId'], -$quantity, 'POS_SALE', 999);
    }

    private function stockOf(int $item): float
    {
        return (float) DB::table('stocks')->where('variant_id', $this->fixture['items'][$item]['variantId'])->value('quantity');
    }

    private function approve(int $audit, array $more = []): TestResponse
    {
        return $this->postJson("/api/stock-audits/$audit/approve", ['uncounted' => 'keep', 'reason' => 'Count', ...$more]);
    }

    private function lines(int $audit): array
    {
        return collect($this->getJson("/api/stock-audits/$audit/lines")->assertOk()->json('data'))->keyBy('code')->all();
    }

    public function test_sales_before_and_after_the_count_survive_approval_and_undo(): void
    {
        $audit = $this->start();
        $this->sell(0, 10); // Before it is counted: 990 on the shelf, and the counter finds 2 missing.
        $this->scan($audit, 'TEMP-PERF-0001', 988)->assertOk()->assertJsonPath('data.system_qty', 990);
        $this->assertEquals(990, $this->stockOf(0)); // Counting changed nothing.
        $this->sell(0, 5);
        $this->postJson("/api/stock-audits/$audit/submit")->assertOk();
        $line = $this->lines($audit)['TEMP-PERF-0001'];
        $this->assertSame('short', $line['result']);
        $this->assertEquals(-2, $line['difference_qty']);
        $this->assertEquals(-100, $line['value']);

        $this->approve($audit)->assertOk();
        $this->assertEquals(983, $this->stockOf(0)); // 1000 - 10 - 5 - 2: both sales kept.
        $this->assertEquals(1000, $this->stockOf(1)); // Not counted: unchanged.
        $this->approve($audit)->assertStatus(422); // Never applied twice.
        $this->assertEquals(983, $this->stockOf(0));

        $this->sell(0, 3);
        $this->postJson("/api/stock-audits/$audit/reverse")->assertOk();
        $this->assertEquals(982, $this->stockOf(0)); // Only the audit's 2 came back; the later sale stays.
        $this->assertEquals(982, (float) DB::table('stock_batches')->where('variant_id', $this->fixture['items'][0]['variantId'])->sum('remaining_qty'));
        $this->postJson("/api/stock-audits/$audit/reverse")->assertStatus(422);
        $this->assertDatabaseHas('physical_stocks', ['id' => $audit, 'status' => 'reversed']); // Never deleted.
    }

    public function test_an_item_sold_between_two_counts_needs_a_decision(): void
    {
        $audit = $this->start();
        $this->scan($audit, 'TEMP-PERF-0001', 600)->assertOk();
        $this->scan($audit, 'TEMP-PERF-0002', 500)->assertOk();
        $this->scan($audit, 'TEMP-PERF-0002', 500)->assertOk(); // Two counts, no sale in between: fine.
        $this->sell(0, 1);
        $this->scan($audit, 'TEMP-PERF-0001', 400)->assertOk();
        $this->postJson("/api/stock-audits/$audit/submit")->assertOk();
        $lines = $this->lines($audit);
        $this->assertTrue($lines['TEMP-PERF-0001']['moved']);
        $this->assertFalse($lines['TEMP-PERF-0002']['moved']);
        $this->approve($audit)->assertStatus(422)->assertJsonValidationErrors('items');

        // Counted again: clean, and the audit opens for it.
        $this->postJson("/api/stock-audits/$audit/recount", ['items' => [$lines['TEMP-PERF-0001']['id']]])->assertOk();
        $this->getJson("/api/stock-audits/$audit")->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.recount.0.code', 'TEMP-PERF-0001');
        $this->scan($audit, 'TEMP-PERF-0001', 999)->assertOk()->assertJsonPath('data.counted_qty', 999);
        $this->postJson("/api/stock-audits/$audit/submit")->assertOk();
        $this->assertSame('matched', $this->lines($audit)['TEMP-PERF-0001']['result']);
        $this->approve($audit, ['reason' => null])->assertOk(); // Nothing differs, so no reason is asked.
        $this->assertEquals(999, $this->stockOf(0));
    }

    public function test_a_line_can_be_left_out_and_differences_need_a_reason(): void
    {
        $audit = $this->start();
        $this->scan($audit, 'TEMP-PERF-0001', 990);
        $this->scan($audit, 'TEMP-PERF-0002', 1005);
        $this->postJson("/api/stock-audits/$audit/submit")->assertOk();
        $this->postJson("/api/stock-audits/$audit/decide", ['items' => [$this->lines($audit)['TEMP-PERF-0001']['id']], 'decision' => 'skip'])->assertOk();
        $this->approve($audit, ['reason' => null])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->approve($audit)->assertOk();
        $this->assertEquals(1000, $this->stockOf(0));
        $this->assertEquals(1005, $this->stockOf(1));
        // What the audit added has been sold since: it cannot be taken away again.
        $this->sell(1, 1002);
        $this->postJson("/api/stock-audits/$audit/reverse")->assertStatus(422);
        $this->assertDatabaseHas('physical_stocks', ['id' => $audit, 'status' => 'completed']);
    }

    public function test_uncounted_items_stay_or_go_to_zero_as_the_approver_chooses(): void
    {
        $audit = $this->start();
        $this->scan($audit, 'TEMP-PERF-0001', 1000);
        $this->postJson("/api/stock-audits/$audit/submit")->assertOk();
        $this->assertSame('not_counted', $this->lines($audit)['TEMP-PERF-0002']['result']);
        $this->sell(1, 4);
        $this->approve($audit, ['uncounted' => 'zero'])->assertOk();
        $this->assertEquals([1000, 0, 0], [$this->stockOf(0), $this->stockOf(1), $this->stockOf(2)]);
        $this->postJson("/api/stock-audits/$audit/reverse")->assertOk();
        $this->assertEquals([1000, 996, 1000], [$this->stockOf(0), $this->stockOf(1), $this->stockOf(2)]);
    }

    public function test_two_audits_of_one_item_correct_it_once(): void
    {
        [$first, $second] = [$this->start(), $this->start()];
        foreach ([$first, $second] as $audit) {
            $this->scan($audit, 'TEMP-PERF-0001', 990)->assertOk();
            $this->postJson("/api/stock-audits/$audit/submit")->assertOk();
        }
        $this->approve($first)->assertOk();
        $this->assertStringContainsString('1 left as they were', $this->approve($second)->assertOk()->json('message'));
        $this->assertEquals(990, $this->stockOf(0));
    }

    public function test_a_piece_label_counts_once_and_a_retried_scan_is_not_added_again(): void
    {
        $item = $this->fixture['items'][0];
        DB::table('products')->where('id', $item['productId'])->update(['selling_mode' => 'PIECE']);
        Barcode::create(['product_id' => $item['productId'], 'variant_id' => $item['variantId'], 'barcode' => 'PIECE-1', 'direct_purchase_item_id' => 1, 'is_active' => false]);
        $audit = $this->start();
        $key = (string) Str::uuid();
        $this->scan($audit, 'PIECE-1', 5, ['client_key' => $key])->assertOk()->assertJsonPath('data.counted_qty', 1)
            ->assertJsonPath('warning', 'Counted, but this label was already sold or sent back. Check the piece.');
        $this->scan($audit, 'PIECE-1', 5, ['client_key' => $key])->assertOk()->assertJsonPath('data.counted_qty', 1);
        $again = $this->scan($audit, 'PIECE-1')->assertStatus(422);
        $this->assertSame('This label is already counted in this audit.', $again->json('errors.code.0'));

        // Taking the count back frees the label, and the item is "not counted" again.
        $count = $this->getJson("/api/stock-audits/$audit")->json('data.recent.0.id');
        $this->postJson("/api/stock-audits/$audit/counts/$count/undo")->assertOk();
        $this->getJson("/api/stock-audits/$audit")->assertJsonPath('data.counted_lines', 0)->assertJsonPath('data.recount', []);
        $this->assertSame('not_counted', $this->lines($audit)['TEMP-PERF-0001']['result']);
        $this->scan($audit, 'PIECE-1')->assertOk();
    }

    public function test_a_product_code_asks_for_the_size_when_there_are_several(): void
    {
        $item = $this->fixture['items'][0];
        request()->attributes->add(['store_context_write' => true, 'store_context_id' => $this->store, 'store_context_ids' => [$this->store]]);
        $group = SizeGroup::create(['name' => 'Shirts', 'code' => 'SHIRTS']);
        $size = Size::create(['name' => 'XL', 'code' => 'XL', 'size_group_id' => $group->id]);
        $variant = ProductVariant::create(['product_id' => $item['productId'], 'sku' => 'V-XL', 'barcode' => 'V-XL', 'size_id' => $size->id]);
        Stock::create(['store_id' => $this->store, 'product_id' => $item['productId'], 'variant_id' => $variant->id, 'quantity' => 4, 'available_quantity' => 4]);
        DB::table('products')->where('id', $item['productId'])->update(['code' => 'SHIRT']);
        $audit = $this->start();
        $this->scan($audit, 'SHIRT', 4)->assertStatus(409)->assertJsonPath('code', 'CHOOSE_SIZE')->assertJsonPath('data.choices.1.label', 'XL');
        $this->assertDatabaseCount('physical_stock_counts', 0);
        $this->scan($audit, '', 4, ['product_id' => $item['productId'], 'variant_id' => $variant->id])->assertOk()->assertJsonPath('data.size', 'XL');
        $this->scan($audit, 'NO-SUCH')->assertStatus(422);
    }

    public function test_a_brand_audit_refuses_other_items_and_lists_only_its_own(): void
    {
        $brand = DB::table('brands')->insertGetId(['name' => 'Ramraj', 'code' => 'RAM', 'store_id' => $this->store, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        Product::withoutGlobalScopes()->whereKey($this->fixture['items'][0]['productId'])->update(['brand_id' => $brand]);
        $audit = $this->start(['scope_type' => 'brand', 'scope_ids' => [$brand]]);
        $this->scan($audit, 'TEMP-PERF-0002', 1)->assertStatus(422);
        $this->scan($audit, 'TEMP-PERF-0001', 1)->assertOk();
        $this->getJson("/api/stock-audits/$audit")->assertJsonPath('data.expected_lines', 1)->assertJsonPath('data.scope.label', 'Ramraj');
        $this->assertCount(1, $this->lines($audit));
        $this->postJson('/api/stock-audits', ['scope_type' => 'brand', 'scope_ids' => []])->assertStatus(422);
    }

    public function test_counters_count_but_cannot_see_a_blind_audits_stock_or_change_anything(): void
    {
        $audit = $this->start(['blind' => true]);
        $this->as('store_user', ['/store/physical-stock-audit' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => true]]);
        $this->assertArrayNotHasKey('system_qty', $this->scan($audit, 'TEMP-PERF-0001', 990)->assertOk()->json('data'));
        $this->getJson("/api/stock-audits/$audit/lines")->assertForbidden();
        $this->assertArrayNotHasKey('different_lines', $this->getJson('/api/stock-audits')->assertOk()->json('data.0'));
        $this->postJson("/api/stock-audits/$audit/submit")->assertOk();
        foreach (['approve', 'recount', 'decide', 'reverse', 'cancel'] as $action) {
            $this->postJson("/api/stock-audits/$audit/$action", ['uncounted' => 'keep'])->assertForbidden();
        }
        $this->putJson('/api/stock-audits/settings', ['approve_role' => 'supervisor', 'reason_required' => false, 'blind' => false, 'uncounted' => 'keep'])->assertForbidden();
        $this->as('cashier');
        $this->postJson('/api/stock-audits', ['scope_type' => 'store'])->assertForbidden();

        // A supervisor approves, but does not see cost values.
        $this->as('supervisor');
        $this->assertArrayNotHasKey('value', $this->lines($audit)['TEMP-PERF-0001']);
        $this->as('admin');
        $this->putJson('/api/stock-audits/settings', ['approve_role' => 'manager', 'reason_required' => false, 'blind' => false, 'uncounted' => 'zero'])->assertOk();
        $this->as('supervisor');
        $this->approve($audit)->assertForbidden(); // This store wants a manager.
        $this->as('manager');
        $this->approve($audit, ['reason' => null])->assertOk();
        $this->assertEquals(990, $this->stockOf(0));
    }

    public function test_another_stores_audit_is_out_of_reach(): void
    {
        $other = Store::create(['name' => 'Other', 'code' => 'OTHER-AUD', 'is_active' => true]);
        $theirs = DB::table('physical_stocks')->insertGetId(['store_id' => $other->id, 'audit_no' => 'X-1', 'audit_date' => now(), 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson("/api/stock-audits/$theirs")->assertNotFound();
        $this->scan($theirs, 'TEMP-PERF-0001')->assertNotFound();
        $this->assertCount(0, $this->getJson('/api/stock-audits')->json('data'));
    }

    public function test_reports_and_alerts_ignore_a_half_finished_count(): void
    {
        $audit = $this->start();
        $this->scan($audit, 'TEMP-PERF-0001', 1);
        $alerts = fn () => collect($this->getJson('/api/notifications')->assertOk()->json('data'))->where('type', 'PHYSICAL_STOCK_VARIANCE');
        $report = fn () => $this->getJson('/api/sales-reports/store/stock_audit')->assertOk()->json('data');
        $this->assertCount(0, $alerts());
        $this->assertCount(0, $report());
        $this->postJson("/api/stock-audits/$audit/submit")->assertOk();
        $this->assertCount(1, $alerts());
        $this->assertCount(1, $report());
        $this->postJson("/api/stock-audits/$audit/cancel")->assertOk();
        $this->assertEquals(1000, $this->stockOf(0));
        $this->assertSame('cancelled', PhysicalStock::withoutGlobalScopes()->find($audit)->status);
    }

    public function test_the_stores_other_server_applies_what_was_approved_here_not_its_own_stock(): void
    {
        StoreLocalNode::create(['store_id' => $this->store, 'tenant_key' => 'tenant-1', 'sync_token' => 'token-1', 'enabled' => true, 'id_slot' => 4]);
        $audit = $this->start();
        // Here the counter found 2 short of 990; this server has not received the sales yet and still says 1000.
        $trusted = ['X-Sync-Replay' => '1', 'X-Tenant-Key' => 'tenant-1', 'X-Sync-Token' => 'token-1', 'X-Company-Scope-Id' => (string) $this->store, 'X-Sync-Actor' => 'audit-manager'];
        $this->withHeaders($trusted);
        $this->scan($audit, 'TEMP-PERF-0001', 988, ['_audit' => ['system' => 990, 'movement' => 7, 'moved' => false]])->assertOk();
        $this->postJson("/api/stock-audits/$audit/submit")->assertOk();
        $this->approve($audit, ['_audit' => ['keys' => [], 'applied' => [$this->fixture['items'][0]['productId'].':'.$this->fixture['items'][0]['variantId'] => -2]]])->assertOk();
        $this->assertEquals(998, $this->stockOf(0));
        $this->flushHeaders();

        // Anyone else sending those fields is ignored: the server uses its own stock.
        $this->as('manager');
        $second = $this->start();
        $this->scan($second, 'TEMP-PERF-0002', 1000, ['_audit' => ['system' => 1, 'movement' => 0, 'moved' => false]])->assertOk()->assertJsonPath('data.system_qty', 1000);
    }
}
