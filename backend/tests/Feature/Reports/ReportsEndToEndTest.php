<?php

namespace Tests\Feature\Reports;

use App\Services\Inventory\StockService;
use App\Services\Reports\AnalysisFields;
use App\Services\Reports\ReportSummaryService;
use App\Services\Sales\CashRegisterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/**
 * A shop day made through the same API the screens use: a purchase, labels, three sales (cash with a discount, card,
 * credit), a customer return and a return to the supplier. Then every list the report pages read, every report and
 * every summary layout is asked for, and the numbers are checked against what happened.
 * With REPORT_SNAPSHOT set to a file path, the answers are saved there for the report pages' own column code.
 */
class ReportsEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private int $productId;

    private int $variantId;

    protected function setUp(): void
    {
        parent::setUp();
        // Midday, so the server's day and the shop's day are the same whatever time the tests run.
        $this->travelTo(now()->setTime(8, 0));
        $this->fixture = PosPerformanceFixture::create(1);
        $user = $this->fixture['user'];
        Sanctum::actingAs($user);
        $storeId = $this->fixture['store']->id;
        $this->withHeader('X-Company-Scope-Id', (string) $storeId);
        $this->makeTheDay($storeId, $user);
    }

    private function makeTheDay(int $storeId, $user): void
    {
        $now = now();
        $purchaseTax = DB::table('taxes')->insertGetId(['name' => 'GST 5', 'code' => 'G5', 'rate' => 5, 'store_id' => $storeId, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $brand = DB::table('brands')->insertGetId(['name' => 'Ramraj', 'code' => 'RAM', 'store_id' => $storeId, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $category = DB::table('categories')->insertGetId(['name' => 'Shirts', 'code' => 'SHI', 'store_id' => $storeId, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $this->productId = DB::table('products')->insertGetId(['company_id' => $storeId, 'name' => 'Cotton Shirt', 'code' => 'CSHIRT', 'selling_mode' => 'PIECE',
            'brand_id' => $brand, 'category_id' => $category, 'hsn_code' => '6205', 'tax_id' => $purchaseTax, 'purchase_tax_id' => $purchaseTax, 'sales_tax_id' => $purchaseTax,
            'cost_price' => 200, 'selling_price' => 400, 'mrp' => 450, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $supplier = $this->postJson('/api/suppliers', ['name' => 'Tiruppur Mills', 'code' => 'TPM'])->assertCreated()->json('data.id');
        $customer = $this->postJson('/api/customers', ['name' => 'Asha', 'phone' => '9000000001'])->assertSuccessful()->json('data.id');
        $salesman = DB::table('employees')->insertGetId(['store_id' => $storeId, 'name' => 'Ravi', 'code' => 'E1', 'salary' => 0, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        // Bought and labelled: 10 pieces at 200.
        $purchase = $this->postJson('/api/direct-purchases', ['companyId' => $storeId, 'supplierId' => $supplier, 'supplierName' => 'Tiruppur Mills', 'purchaseType' => 'Direct',
            'invoiceNo' => 'TPM-501', 'invoiceDate' => $now->toDateString(), 'igst' => false, 'taxLines' => [], 'billValue' => 2100, 'otherCharges' => 0, 'billTax' => 100, 'taxAmount' => 100,
            'purDiscount' => 0, 'total' => 2100, 'items' => [['sNo' => 1, 'productId' => $this->productId, 'productName' => 'Cotton Shirt', 'qty' => 10, 'cost' => 200,
                'discount' => 0, 'marginPerc' => 100, 'price' => 420, 'amount' => 4200, 'purchaseTaxPerc' => 5, 'jumpDetails' => []]]])->assertCreated()->json('data.id');
        $line = $this->getJson("/api/direct-purchases/$purchase")->assertOk()->json('data.items.0');
        $this->postJson('/api/barcodes/generate', ['directPurchaseId' => $purchase, 'codeType' => 'barcode', 'items' => [['sourceItemId' => $line['id'],
            'directPurchaseItemId' => $line['id'], 'productId' => $this->productId, 'productName' => 'Cotton Shirt', 'qty' => 10, 'cost' => 200, 'marginPerc' => 100,
            'sellingPrice' => 400, 'mrp' => 450, 'discountPerc' => 0, 'finalPrice' => 400]]])->assertSuccessful();
        $this->putJson("/api/direct-purchases/$purchase", ['invoiceWorkflowStatus' => 'invoice_completed'])->assertOk();
        $codes = DB::table('barcodes')->where('direct_purchase_id', $purchase)->orderBy('id')->get(['id', 'variant_id']);
        $this->variantId = (int) $codes[0]->variant_id;

        app(CashRegisterService::class)->open($storeId, $user->id, ['counterId' => $user->counter_id, 'opening_cash' => 500]);
        $piece = fn (int $n, array $extra = []) => ['productId' => $this->productId, 'variantId' => $this->variantId, 'barcodeId' => $codes[$n]->id, 'productName' => 'Cotton Shirt',
            'qty' => 1, 'price' => 400, 'discount' => 0, 'tax' => 5, 'salesManId' => $salesman, 'salesManName' => 'Ravi', ...$extra];
        $sell = fn (array $items, array $pay, string $as = 'paid_settled') => $this->postJson('/api/pos-sales', ['checkoutKey' => (string) Str::uuid(),
            'saleSaveAs' => $as, 'customerId' => $customer, ...$pay, 'items' => $items])->assertCreated()->json('data.id');

        // Cash: 2 pieces, 40 off one. (400 + 360) + 5% = 798.  Card: 420.  Credit: 420.
        $cashSale = $sell([$piece(0, ['discount' => 40]), $piece(1)], ['cashAmount' => 798]);
        $sell([$piece(2)], ['cardAmount' => 420]);
        $sell([$piece(3)], ['isCredit' => true], 'unsettled');

        $this->postJson('/api/pos-returns', ['sourcePosSaleId' => $cashSale, 'returnReasonName' => 'Size issue', 'items' => [
            ['productId' => $this->productId, 'variantId' => $this->variantId, 'barcodeId' => $codes[1]->id, 'qty' => 1, 'price' => 400]]])->assertSuccessful();

        $row = $this->getJson('/api/purchase-returns/stock-search?invoiceNo=TPM-501')->assertOk()->json('data.0');
        $this->postJson('/api/purchase-returns', ['returnDate' => $now->toDateString(), 'supplierId' => $supplier, 'remarks' => 'Torn',
            'items' => [['barcodeId' => $row['barcodeId'], 'returnQty' => 1, 'rate' => $row['rate']]]])->assertCreated();
    }

    /** Every list the Sales, Warehouse and Analytical report pages read, as those pages ask for it. */
    private function endpoints(): array
    {
        $today = now()->toDateString();
        $from = now()->subDays(30)->toDateString();
        $lists = ['agents', 'barcodes', 'barcodes/physical-stock', 'cash-closings', 'cash-openings', 'companies', 'customer-orders', 'customers', 'dealer-invoices',
            'dealer-invoice-returns', 'direct-purchases', 'employees', 'inventory-entries', 'invoices', 'pos-returns', 'pos-sales', 'products', 'purchase-orders/suggestions',
            'purchase-returns', 'sales-on-approval', 'settlements', 'supplier-payments', 'supplier-payments/pending', 'suppliers', 'taxes', 'transport-entries'];
        $urls = array_map(fn ($url) => "/api/$url?all=true", $lists);
        foreach (['open', 'credit', 'canceled'] as $status) {
            $urls[] = "/api/settlements/unpaid-bills?all=true&status=$status";
        }
        foreach (['scheduled_messages', 'gift_credit_issues', 'gift_credit_uses', 'coupon_issues', 'coupon_uses', 'gift_issues', 'stock_aging', 'shelf_period',
            'incentives', 'loyalty_redemptions', 'stock_audit'] as $report) {
            $urls[] = "/api/sales-reports/store/$report?all=true";
        }
        foreach (['po_lines', 'po_summary', 'purchase_tax', 'purchase_tax_summary', 'section_purchase', 'section_returns', 'cancelled_returns', 'outwards',
            'outward_lines', 'stock_movement', 'pending_inward', 'pending_outward', 'retail_stock'] as $report) {
            $urls[] = "/api/warehouse-reports/data/$report?all=true";
        }
        foreach (['location_summary', 'company_summary', 'date_summary', 'bill_summary', 'gst_bill_summary', 'bill_tax_summary', 'discount_bills'] as $mode) {
            $urls[] = "/api/pos-sales/summary-report?mode=$mode&from=$from&to=$today";
        }
        $urls[] = "/api/pos-sales/summary-report?mode=day_metrics&day=$today&from=$from&to=$today";
        $urls[] = '/api/analytical/dashboard';

        return $urls;
    }

    /** Vouchers, a credit note, a coupon, their uses, a free gift and dealer bills, each with one that must not count. */
    private function seedGiftsAndDealerBills(): void
    {
        $store = $this->fixture['store']->id;
        $customer = DB::table('customers')->where('name', 'Asha')->value('id');
        $sale = DB::table('pos_sales')->where('store_id', $store)->orderBy('id')->value('id');
        $credit = fn (string $kind, string $number, float $amount, float $balance, string $status, ?string $expires = null) => DB::table('gift_credits')->insertGetId([
            'store_id' => $store, 'kind' => $kind, 'number' => $number, 'customer_id' => $kind === 'COUPON' ? null : $customer, 'buyer_name' => $kind === 'COUPON' ? 'Walk-in' : null,
            'issued_on' => now()->toDateString(), 'expires_on' => $expires, 'original_amount' => $amount, 'balance' => $balance, 'status' => $status,
            'created_at' => now(), 'updated_at' => now()]);
        $voucher = $credit('GIFT_VOUCHER', 'GV-1', 500, 300, 'ACTIVE');
        $credit('GIFT_VOUCHER', 'GV-2', 150, 150, 'ACTIVE', now()->subDay()->toDateString());
        $credit('CREDIT_NOTE', 'CN-1', 200, 200, 'CANCELLED');
        $coupon = $credit('COUPON', 'CP-1', 100, 40, 'ACTIVE');
        $use = fn (int $id, float $amount, $reversed = null) => DB::table('gift_credit_redemptions')->insert(['store_id' => $store, 'gift_credit_id' => $id,
            'pos_sale_id' => $sale, 'amount' => $amount, 'redeemed_on' => now()->toDateString(), 'reversed_at' => $reversed, 'created_at' => now(), 'updated_at' => now()]);
        $use($voucher, 200);
        $use($voucher, 50, now());
        $use($coupon, 60);
        DB::table('pos_sale_items')->where('pos_sale_id', $sale)->limit(1)->update(['is_gift' => true]);
        $dealer = fn (string $no, ?string $cancelled) => DB::table('dealer_invoices')->insertGetId(['store_id' => $store, 'customer_id' => $customer, 'invoice_no' => $no,
            'invoice_date' => now()->toDateString(), 'subtotal' => 1000, 'tax_amount' => 50, 'grand_total' => 1050, 'status' => 'ACTIVE', 'cancelled_at' => $cancelled,
            'created_at' => now(), 'updated_at' => now()]);
        foreach ([$dealer('DI-1', null), $dealer('DI-2', now())] as $invoice) {
            DB::table('dealer_invoice_items')->insert(['dealer_invoice_id' => $invoice, 'product_id' => $this->productId, 'quantity' => 2, 'price' => 500,
                'tax_amount' => 50, 'total' => 1050, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_every_report_answers_and_adds_up_to_the_day(): void
    {
        $this->seedGiftsAndDealerBills();
        $snapshot = [];
        $failed = [];
        foreach ($this->endpoints() as $url) {
            $response = $this->getJson($url);
            if ($response->status() >= 300) {
                $failed[] = "$url → {$response->status()} ".Str::limit((string) $response->json('message'), 160);

                continue;
            }
            $snapshot[$url] = $response->json();
        }
        $this->assertSame([], $failed, "Reports that did not answer:\n".implode("\n", $failed));

        // What the day did, as the reports must show it.
        $this->assertEquals(6, DB::table('stocks')->where('product_id', $this->productId)->sum('quantity'), '10 bought, 4 sold, 1 back from the customer, 1 back to the supplier');
        $summary = fn (string $module, string $dataset, string $layout) => $this->getJson("/api/{$module}-reports/summary/$dataset?".http_build_query(['layout' => $layout,
            'from' => now()->subDays(30)->toDateString(), 'to' => now()->toDateString()]))->assertOk()->json('data');

        $mismatches = [];
        $service = app(ReportSummaryService::class);
        foreach (['sales', 'warehouse'] as $module) {
            foreach ($service->layouts($module) as $dataset => $entry) {
                $first = null;
                foreach ($entry['layouts'] as $layout) {
                    $data = $summary($module, $dataset, $layout['value']);
                    $types = array_column($data['columns'], 'type', 'key');
                    foreach ($data['totals'] as $key => $total) {
                        // Money and quantities add up to the total line. A percentage does not add, and a count of
                        // distinct bills may be split across groups (one bill, two barcodes), so it can only be more.
                        $sum = round(array_sum(array_column($data['rows'], $key)), 2);
                        $type = $types[$key] ?? 'money';
                        $wrong = match ($type) {
                            'percent' => false,
                            'count' => $sum + 0.011 < (float) $total,
                            default => abs($sum - (float) $total) > 0.011,
                        };
                        if (! $data['capped'] && $wrong) {
                            $mismatches[] = "$module/$dataset/{$layout['value']}: $key rows add to $sum, total says $total";
                        }
                    }
                    // Every breakdown of a dataset counts the same rows (a layout with its own scope, like "bills with a discount", is skipped).
                    if (str_contains($layout['value'], 'discount')) {
                        continue;
                    }
                    if ($first === null) {
                        $first = [$layout['value'], $data['totals']];
                    } elseif ($first[1] != $data['totals']) {
                        $mismatches[] = "$module/$dataset/{$layout['value']}: totals ".json_encode($data['totals'])." differ from {$first[0]} ".json_encode($first[1]);
                    }
                }
            }
        }

        $saleLines = $summary('sales', 'sale_lines', 'item')['totals'];
        $returns = $summary('sales', 'pos_returns', 'date')['totals'];
        $bought = $summary('warehouse', 'direct_purchase_lines', array_key_first(array_flip(array_column($service->layouts('warehouse')['direct_purchase_lines']['layouts'], 'value'))))['totals'];
        $stock = $summary('warehouse', 'stock', $service->layouts('warehouse')['stock']['layouts'][0]['value'])['totals'];
        $sentBack = $summary('warehouse', 'purchase_returns', $service->layouts('warehouse')['purchase_returns']['layouts'][0]['value'])['totals'];
        $facts = ['sale_lines' => $saleLines, 'pos_returns' => $returns, 'direct_purchase_lines' => $bought, 'stock' => $stock, 'purchase_returns' => $sentBack];

        $this->assertEquals(['bills' => 3, 'qty' => 4, 'net' => 1638, 'discount' => 40, 'tax' => 78], $saleLines, 'four pieces sold on three bills');
        $this->assertEquals(['returns' => 1, 'qty' => 1, 'refund' => 420], $returns);
        $this->assertEquals(['bills' => 1, 'qty' => 10, 'amount' => 2100, 'tax' => 100], $bought, 'line tax worked out from the product purchase tax');
        $this->assertEquals(['returns' => 1, 'qty' => 1, 'amount' => 200], $sentBack);
        $this->assertSame('6205', DB::table('direct_purchase_items')->value('hsn_code'), 'HSN taken from the product');
        $pieces = collect($this->getJson('/api/barcodes/physical-stock?all=true')->assertOk()->json('data'))->where('product_id', $this->productId);
        $this->assertEquals(6, $pieces->sum('qty'), 'each piece label counts one while on the shelf');
        $this->assertSame('Tiruppur Mills', $pieces->first()['supplier']);
        $this->assertSame('Ramraj', $pieces->first()['brand']);

        // The new summaries total the same as their lists.
        $list = fn (string $report) => collect($snapshot["/api/sales-reports/store/$report?all=true"]['data']);
        $totals = fn (string $dataset, string $layout) => $summary('sales', $dataset, $layout)['totals'];
        foreach (['date', 'type', 'customer', 'status', 'location'] as $layout) {
            $this->assertEquals(['issued' => 3, 'amount' => 850, 'used' => 200, 'balance' => 450], $totals('gift_credits', $layout), "gift_credits/$layout");
        }
        $issues = $list('gift_credit_issues');
        $this->assertEquals([850, 200, 450], [$issues->sum('amount'), $issues->sum('used'), $issues->sum('balance')]);
        $this->assertEquals(['Active' => 1, 'Expired' => 1, 'Cancelled' => 1], $issues->countBy('status')->all());
        $this->assertEqualsCanonicalizing(['Active', 'Expired', 'Cancelled'], array_column($summary('sales', 'gift_credits', 'status')['rows'], 'label'));
        $this->assertEquals(['issued' => 1, 'amount' => 100, 'used' => 60, 'balance' => 40], $totals('coupons', 'customer'));
        $this->assertEquals(100, $list('coupon_issues')->sum('amount'));
        $this->assertEquals(['uses' => 1, 'amount' => 200], $totals('gift_credit_uses', 'bill'), 'a reversed use is not counted');
        $this->assertEquals(200, $list('gift_credit_uses')->sum('amount'));
        $this->assertEquals(['uses' => 1, 'amount' => 60], $totals('coupon_uses', 'customer'));
        $this->assertEquals(60, $list('coupon_uses')->sum('amount'));
        $gifts = $list('gift_issues');
        $this->assertEquals(['bills' => 1, 'qty' => $gifts->sum('quantity'), 'price_value' => $gifts->sum('price_value'), 'cost_value' => $gifts->sum('cost_value')],
            $totals('gift_items', 'item'));
        foreach (['dealer', 'invoice', 'gst_rate', 'hsn', 'item'] as $layout) {
            $this->assertEquals(['invoices' => 1, 'qty' => 2, 'amount' => 1050, 'tax' => 50], $totals('dealer_lines', $layout), "dealer_lines/$layout leaves out the cancelled bill");
        }
        $this->assertSame('5', (string) $summary('sales', 'dealer_lines', 'gst_rate')['rows'][0]['label']);

        $this->assertEquals([200.0], DB::table('pos_sale_items')->pluck('cost_price')->map(fn ($c) => (float) $c)->unique()->values()->all(), 'each sold line keeps its cost');

        // The layouts keep to the period asked for: a month with nothing in it sums to nothing.
        $empty = [];
        foreach (['sales', 'warehouse'] as $module) {
            foreach ($service->layouts($module) as $dataset => $entry) {
                if (! $entry['dated']) {
                    continue;
                }
                $data = $this->getJson("/api/{$module}-reports/summary/$dataset?".http_build_query(['layout' => $entry['layouts'][0]['value'],
                    'from' => now()->subYear()->toDateString(), 'to' => now()->subYear()->addMonth()->toDateString()]))->assertOk()->json('data');
                if ($data['rows'] !== [] || array_filter($data['totals'])) {
                    $empty[] = "$module/$dataset shows ".json_encode($data['totals']).' for a month a year ago';
                }
            }
        }
        $this->assertSame([], $empty, implode("\n", $empty));

        // And to the store asked for: another store's sale and purchase do not move these totals.
        $other = DB::table('stores')->insertGetId(['name' => 'Other Branch', 'code' => 'OTHER', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $otherSale = DB::table('pos_sales')->insertGetId(['store_id' => $other, 'user_id' => $this->fixture['user']->id, 'invoice_no' => 'OTHER-1', 'sale_date' => now(), 'subtotal' => 999, 'grand_total' => 999,
            'paid_amount' => 999, 'payment_mode' => 'CASH', 'status' => 'PAID', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pos_sale_items')->insert(['pos_sale_id' => $otherSale, 'product_id' => $this->productId, 'quantity' => 9, 'selling_price' => 111, 'subtotal' => 999,
            'created_at' => now(), 'updated_at' => now()]);
        $this->assertEquals($saleLines, $summary('sales', 'sale_lines', 'item')['totals'], 'another store\'s sale is not counted');
        foreach (['date', 'customer', 'salesman', 'location'] as $layout) {
            $this->assertEquals($saleLines, $summary('sales', 'sale_lines', $layout)['totals'], "sale_lines/$layout keeps to this store");
        }

        $this->assertSame([], $mismatches, "Summary layouts that disagree:\n".implode("\n", $mismatches));
    }

    /** Stock on the shelf leads back to the invoice it was bought on; stock with no purchase stays in the totals. */
    public function test_stock_analyzer_groups_by_the_purchase(): void
    {
        $rows = fn (string $field) => collect($this->getJson("/api/stock-analyzer?groupBy=$field")->assertOk()->json('data'))->pluck('qty', 'description')->map(fn ($qty) => (float) $qty)->all();
        DB::table('stocks')->where('product_id', '!=', $this->productId)->delete(); // the fixture's other item
        DB::table('stock_batches')->where('variant_id', '!=', $this->variantId)->delete();
        $day = DB::table('direct_purchases')->value('invoice_date');
        $day = Carbon::parse($day);
        // Of the 6 on the shelf, the piece a customer brought back came in with a return, not with a purchase.
        $this->assertEquals([$day->format('d-m-Y') => 5, 'No invoice recorded' => 1], $rows('invoice_date'));
        $this->assertEquals(['TPM-501 (Tiruppur Mills)' => 5, 'No invoice recorded' => 1], $rows('invoice_no'));
        $this->assertEquals(['Tiruppur Mills' => 5, 'Not recorded' => 1], $rows('supplier'));
        $this->assertEquals([$day->format('M Y') => 5, 'No purchase recorded' => 1], $rows('purchase_month'));
        $this->assertEquals(['0 to 30 days' => 6], $rows('stock_age_range'));
        $this->assertEquals(['₹250 to ₹499.99' => 6], $rows('sale_rate_range'));

        // An entry made against a purchase invoice leads to it; stock from no purchase is still counted.
        $storeId = $this->fixture['store']->id;
        $supplier = DB::table('suppliers')->value('id');
        $row = ['store_id' => $storeId, 'created_at' => now(), 'updated_at' => now()];
        $invoice = DB::table('purchase_invoices')->insertGetId([...$row, 'supplier_id' => $supplier, 'invoice_no' => 'PI-1', 'supplier_invoice_no' => 'TPM-600', 'invoice_date' => '2026-01-05', 'supplier_invoice_date' => '2026-01-02']);
        $entry = DB::table('inventory_entries')->insertGetId([...$row, 'entry_no' => 'IE-1', 'entry_date' => '2026-01-06', 'invoice_id' => $invoice]);
        $stock = app(StockService::class);
        $stock->adjust($storeId, $this->productId, $this->variantId, 3, 'INVENTORY_ENTRY', $entry, 200);
        DB::table('stocks')->insert([...$row, 'product_id' => $this->productId, 'variant_id' => null, 'quantity' => 7]);
        $this->assertEquals(['02-01-2026' => 3, $day->format('d-m-Y') => 5, 'No invoice recorded' => 8], $rows('invoice_date'));
        $this->assertSame('02-01-2026', array_key_first($rows('invoice_date')), 'oldest first');
        $this->assertEquals(3, $rows('invoice_no')['TPM-600 (Tiruppur Mills)']);
        $this->assertEquals(['Tiruppur Mills' => 8, 'Not recorded' => 8], $rows('supplier'));
    }

    /**
     * The Analytical pages read the same day: 4 pieces sold (1638 with tax, 1560 before), 1 returned (420, 400 before tax),
     * 10 bought at 200 (+5% tax), 6 on the shelf. Each "group by" the pages offer answers and its rows add up to its totals.
     */
    public function test_analytics_pages_show_the_day(): void
    {
        $js = file_get_contents(base_path('../frontend/src/features/analytical/utils/analysisFields.js'));
        $listed = fn (string $name) => preg_match("/const $name = \\[(.*?)\\];/s", $js, $m) ? preg_split('/[^a-z_]+/', $m[1], -1, PREG_SPLIT_NO_EMPTY) : [];
        $this->assertEqualsCanonicalizing(AnalysisFields::of('stock'), [...$listed('ITEM'), ...$listed('PURCHASE')], 'the page offers what the server groups by');
        $this->assertEqualsCanonicalizing(AnalysisFields::of('sales'), [...$listed('ITEM'), ...$listed('BILL')]);
        $this->assertEqualsCanonicalizing(AnalysisFields::of('items'), $listed('ITEM'));
        foreach (['/api/sales-comparer' => ['sales', ['qty_sold', 'net_amount', 'net_cost']], '/api/sales-vs-purchase' => ['items', ['qty_sold', 'sale_amount', 'purchase_amount']],
            '/api/sales-vs-stock' => ['items', ['sold_pieces', 'stock_pieces']], '/api/stock-analyzer' => ['stock', ['qty', 'cost_price', 'sale_price']]] as $url => [$page, $sums]) {
            $brand = $this->getJson("$url?groupBy=brand")->json('totals');
            foreach (AnalysisFields::of($page) as $field) {
                $data = $this->getJson("$url?groupBy=$field")->assertOk()->json();
                $this->assertArrayNotHasKey('notice', $data, "$url by $field");
                foreach ($sums as $key) {
                    $this->assertEqualsWithDelta($data['totals'][$key], collect($data['data'])->sum($key), 0.05, "$url by $field: rows add up to the $key total");
                    $this->assertEqualsWithDelta($brand[$key], $data['totals'][$key], 0.05, "$url by $field has the same $key total as by brand");
                }
            }
            $this->assertStringContainsString('not kept in Vynerix', $this->getJson("$url?groupBy=gln_no")->assertOk()->json('notice'));
        }

        $comparer = $this->getJson('/api/sales-comparer?groupBy=brand')->json('totals');
        $this->assertEquals(['qty_sold' => 4, 'qty_returned' => 1, 'net_qty' => 3, 'net_amount' => 1160, 'net_cost' => 600, 'total_discount' => 40,
            'margin_perc' => 48.28, 'markup_perc' => 93.33], $comparer, 'before tax and net of the return');
        $vsPurchase = $this->getJson('/api/sales-vs-purchase?groupBy=brand')->json('totals');
        $this->assertEquals(['qty_sold' => 4, 'qty_returned' => 1, 'net_qty' => 3, 'sale_amount' => 1160, 'purchase_amount' => 2000, 'sale_price' => 386.67,
            'purchase_price' => 200, 'margin_perc' => 48.28, 'markup_perc' => 93.34], $vsPurchase, 'a sold piece against a bought piece');
        $vsStock = collect($this->getJson('/api/sales-vs-stock?groupBy=brand')->json('data'))->firstWhere('description', 'Ramraj');
        $this->assertEquals(['sold_pieces' => 4, 'stock_pieces' => 6], collect($vsStock)->only(['sold_pieces', 'stock_pieces'])->all());
        $stock = collect($this->getJson('/api/stock-analyzer?groupBy=brand')->json('data'))->firstWhere('description', 'Ramraj');
        $this->assertEquals(['qty' => 6, 'cost_price' => 1200, 'sale_price' => 2400], collect($stock)->only(['qty', 'cost_price', 'sale_price'])->all());

        foreach (['revenue' => 1638, 'qty' => 4, 'bills' => 3] as $measure => $expected) {
            foreach ([['store', 'month'], ['store', 'payment_mode'], ['month', 'payment_mode'], ['payment_mode', 'store']] as [$row, $column]) {
                $pivot = $this->getJson("/api/sales-pivot?row_by=$row&column_by=$column&measure=$measure")->assertOk()->json();
                $this->assertEqualsWithDelta($expected, $pivot['grandTotal'], 0.01, "sales pivot $measure by $row x $column");
            }
        }
        foreach (['qty' => 6, 'cost_value' => 1200, 'retail_value' => 2400] as $measure => $expected) {
            $pivot = $this->getJson("/api/stock-pivot?row_by=brand&column_by=store&measure=$measure")->assertOk()->json();
            $brand = collect($pivot['rows'])->firstWhere('label', 'Ramraj')['key'];
            $this->assertEqualsWithDelta($expected, $pivot['rowTotals'][$brand], 0.01, "stock pivot $measure for the brand");
            $this->assertEqualsWithDelta(array_sum($pivot['rowTotals']), $pivot['grandTotal'], 0.01, "stock pivot $measure adds up");
        }
        foreach (['product', 'supplier'] as $rowBy) {
            $this->assertEquals(10, $this->getJson("/api/supplier-product-analytics?row_by=$rowBy&measure=qty")->assertOk()->json('grandTotal'));
            $this->assertEquals(2100, $this->getJson("/api/supplier-product-analytics?row_by=$rowBy&measure=amount")->json('grandTotal'), 'what the supplier billed');
        }
        $this->getJson('/api/purchase-orders/suggestions')->assertOk();
    }
}
