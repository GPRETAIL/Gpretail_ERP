<?php

namespace Tests\Feature\Dashboards;

use App\Services\Accounting\StockValuation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** Every screen that shows what the stock is worth gives the figure the Balance Sheet uses. */
class StockValueTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dashboard_the_item_page_and_the_books_agree_on_the_stock_value(): void
    {
        $fixture = PosPerformanceFixture::create(1);
        Sanctum::actingAs($fixture['user']);
        $storeId = $fixture['store']->id;
        // The product's cost was changed after the goods were bought: the goods still cost what was paid.
        DB::table('products')->update(['cost_price' => 999]);
        DB::table('stock_batches')->update(['cost_price' => 50]);
        $books = StockValuation::at($storeId, now(config('app.business_timezone'))->toDateString());
        $this->assertGreaterThan(0, $books);

        $this->assertEquals($books, $this->getJson('/api/items/dashboard-summary')->assertOk()->json('data.totalStockValue'));
        $cards = collect($this->getJson('/api/dashboard')->assertOk()->json('data'))->flatten(2)->filter(fn ($v) => is_numeric($v) && (float) $v === $books);
        $this->assertNotEmpty($cards, 'the dashboard card');
        $this->assertEquals($books, collect($this->getJson('/api/warehouse/dashboard')->assertOk()->json('data.valuation.by_category'))->sum('cost_value'));
    }
}
