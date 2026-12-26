<?php

namespace Tests\Feature\Warehouse;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Services\Documents\InvoiceOcrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/** AI Purchase Invoice: reading a supplier's bill. The bills here are made up. */
class InvoiceOcrServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set(['services.gemini.key' => '', 'services.openai.key' => '', 'services.space_ocr.key' => '', 'ocr_space.key' => '',
            'services.gemini.model' => 'gemini-1.5-flash', 'services.openai.model' => 'gpt-4o-mini']);
    }

    private function photo(string $name = 'bill.jpg', int $width = 60, int $height = 80): UploadedFile
    {
        return UploadedFile::fake()->image($name, $width, $height);
    }

    /** Rows of an estimate, numbered from $first; names that start with a number are the ones that get mixed up. */
    private function rows(int $first, int $count): array
    {
        return array_map(fn ($n) => ['sr_no' => $n, 'description' => ($n % 3 ? '' : "$n ").'PLATE SET '.$n, 'quantity' => $n % 7 + 1, 'rate' => 10.5 * ($n % 5 + 1),
            'amount' => ($n % 7 + 1) * 10.5 * ($n % 5 + 1)], range($first, $first + $count - 1));
    }

    private function sum(array $rows): float
    {
        return array_sum(array_column($rows, 'amount'));
    }

    private function gemini(array $bill, string $finish = 'STOP')
    {
        return Http::response(['candidates' => [['finishReason' => $finish, 'content' => ['parts' => [
            ['thought' => true, 'text' => 'Let me look at the rows.'], ['text' => json_encode($bill)]]]]]]);
    }

    private function prompt($request): string
    {
        return $request->data()['contents'][0]['parts'][1]['text'];
    }

    public function test_both_sides_of_a_long_estimate_are_read_together_and_nothing_is_made_up(): void
    {
        config()->set('services.gemini.key', 'secret-key');
        [$front, $back] = [$this->rows(1, 42), $this->rows(43, 25)];
        $total = $this->sum($front) + $this->sum($back);
        $empty = [['sr_no' => 68, 'description' => '', 'quantity' => null, 'rate' => null, 'amount' => null], ['sr_no' => 69, 'description' => '-', 'amount' => '-']];
        Http::fake(fn ($request) => str_contains($this->prompt($request), 'photo 1 of 2')
            ? $this->gemini(['items' => $front, 'page_total' => $this->sum($front), 'document_type' => 'ESTIMATE'])
            : $this->gemini(['items' => [...$back, ...$empty], 'page_total' => $this->sum($back), 'brought_forward' => $this->sum($front), 'totals' => ['grand_total' => $total]]));

        $result = app(InvoiceOcrService::class)->extract([$this->photo('front.jpg'), $this->photo('back.jpg')]);

        $bill = $result['invoice'];
        $this->assertCount(67, $bill['items']);
        $this->assertSame(['3 PLATE SET 3', 3, 0.0, null, null], [$bill['items'][2]['description'], $bill['items'][2]['sr_no'], $bill['items'][2]['tax_percent'], $bill['items'][2]['mrp'], $bill['items'][2]['check']]);
        $this->assertEqualsWithDelta($total, $bill['totals']['grand_total'], 0.01);
        $this->assertTrue($bill['totals']['adds_up']);
        $this->assertNull($bill['supplier']['name']);
        $this->assertNull($bill['invoice']['number']);
        $this->assertSame(['not_printed'], array_column($result['warnings'], 'code'));
        Http::assertSentCount(2);
        // The key never appears in the address (it would be written to error logs), and a closed model is not asked.
        Http::assertSent(fn ($request) => $request->hasHeader('x-goog-api-key', 'secret-key') && ! str_contains($request->url(), 'secret-key')
            && str_contains($request->url(), 'gemini-3.8-flash') && $request->data()['generationConfig']['maxOutputTokens'] === 65536);
    }

    public function test_a_page_that_does_not_add_up_is_read_again_and_the_better_reading_kept(): void
    {
        config()->set('services.gemini.key', 'k');
        $rows = $this->rows(1, 10);
        $misread = array_replace($rows, [3 => ['quantity' => 60] + $rows[3]]);
        unset($misread[7]);
        Http::fake(function ($request) use ($rows, $misread) {
            $again = str_contains($this->prompt($request), 'READ ONCE ALREADY');
            if ($again) {
                $this->assertStringContainsString('Row 4 PLATE SET 4: 60 x 52.5', $this->prompt($request));
                $this->assertStringContainsString('serial number 8', $this->prompt($request));
            }

            return $this->gemini(['items' => $again ? $rows : array_values($misread), 'page_total' => $this->sum($rows)]);
        });

        $bill = app(InvoiceOcrService::class)->extract($this->photo())['invoice'];
        $this->assertCount(10, $bill['items']);
        $this->assertTrue($bill['totals']['adds_up']);
        Http::assertSentCount(2);
    }

    public function test_figures_that_still_do_not_add_up_are_marked_for_the_user(): void
    {
        config()->set('services.gemini.key', 'k');
        $rows = $this->rows(1, 6);
        $rows[1]['quantity'] = 90;
        unset($rows[4]);
        Http::fake(fn () => $this->gemini(['items' => array_values($rows), 'page_total' => $this->sum($this->rows(1, 6))]));

        $result = app(InvoiceOcrService::class)->extract($this->photo());
        $this->assertSame(['rows', 'missing_rows', 'total', 'not_printed'], array_column($result['warnings'], 'code'));
        $this->assertStringContainsString('Line 5 of the bill was not read', $result['warnings'][1]['message']);
        $this->assertStringContainsString('90 x 31.5', $result['invoice']['items'][1]['check']);
        $this->assertFalse($result['invoice']['totals']['adds_up']);
    }

    public function test_a_sideways_photo_is_turned_upright_and_read_again(): void
    {
        config()->set('services.gemini.key', 'k');
        $sizes = [];
        Http::fake(function ($request) use (&$sizes) {
            $sizes[] = array_slice(getimagesizefromstring(base64_decode($request->data()['contents'][0]['parts'][0]['inline_data']['data'])), 0, 2);

            return $this->gemini(['turn_clockwise' => count($sizes) === 1 ? 270 : 0, 'items' => $this->rows(43, 3)]);
        });

        $result = app(InvoiceOcrService::class)->extract($this->photo('back.jpg', 160, 120));
        $this->assertSame([[160, 120], [120, 160]], $sizes);
        // Its rows start at 43: the page before it is missing.
        $this->assertStringContainsString('The first line read is number 43', $result['warnings'][0]['message']);
    }

    public function test_a_photo_turned_the_wrong_way_is_turned_once_more(): void
    {
        config()->set('services.gemini.key', 'k');
        $top = imagecreatetruecolor(160, 120); // Dark on its left side, which is the top of the bill.
        imagefilledrectangle($top, 0, 0, 159, 119, (int) imagecolorallocate($top, 255, 255, 255));
        imagefilledrectangle($top, 0, 0, 39, 119, 0);
        imagejpeg($top, $path = (string) tempnam(sys_get_temp_dir(), 'bill'));
        $seen = [];
        Http::fake(function ($request) use (&$seen) {
            $picture = imagecreatefromstring(base64_decode($request->data()['contents'][0]['parts'][0]['inline_data']['data']));
            $dark = fn (int $x, int $y) => (imagecolorat($picture, $x, $y) & 255) < 128;
            $seen[] = $dark((int) (imagesx($picture) / 2), 5) ? 'upright' : ($dark((int) (imagesx($picture) / 2), imagesy($picture) - 5) ? 'upside down' : 'sideways');
            $wrong = [['quantity' => 99] + $this->rows(43, 1)[0], ...$this->rows(44, 2)];

            return $this->gemini(match (end($seen)) {
                'sideways' => ['turn_clockwise' => 270, 'items' => $wrong], // It has to be 90.
                'upside down' => ['turn_clockwise' => 180, 'items' => $wrong],
                default => ['turn_clockwise' => 0, 'items' => $this->rows(43, 3)],
            });
        });

        $bill = app(InvoiceOcrService::class)->extract(new UploadedFile($path, 'back.jpg', 'image/jpeg', null, true))['invoice'];
        unlink($path);
        $this->assertSame(['sideways', 'upside down', 'upright'], $seen);
        $this->assertSame([null, null, null], array_column($bill['items'], 'check'));
    }

    public function test_gst_is_taken_from_the_bill_and_the_shop_is_never_its_own_supplier(): void
    {
        config()->set('services.gemini.key', 'k');
        Http::fake(fn () => $this->gemini([
            'supplier' => ['name' => 'Main Store', 'gstin' => null], 'buyer' => ['name' => 'Sample Traders', 'gstin' => '29AAAAAOOOOA1Z5'],
            'invoice' => ['number' => 'ST-12', 'date' => '16-9-2026', 'due_date' => null],
            'items' => [['sr_no' => 1, 'description' => 'Cotton Shirt', 'hsn' => '6105', 'quantity' => 10, 'rate' => '1,000.00', 'amount' => '10,000.00', 'mrp' => 1599],
                ['sr_no' => 2, 'description' => 'Linen Shirt', 'quantity' => null, 'rate' => 500, 'amount' => 1000]],
            'page_total' => 11000, 'tax' => ['cgst' => 275, 'sgst' => 275, 'round_off' => '(-) 0.40'], 'totals' => ['grand_total' => '11,549.60'],
        ]));

        $bill = app(InvoiceOcrService::class)->extract($this->photo(), ['name' => 'MAIN STORE', 'gstin' => null])['invoice'];
        $this->assertSame(['Sample Traders', '29AAAAA0000A1Z5'], [$bill['supplier']['name'], $bill['supplier']['gstin']]);
        $this->assertSame(['ST-12', '2026-09-16'], [$bill['invoice']['number'], $bill['invoice']['date']]);
        $this->assertSame([5.0, 5.0], array_column($bill['items'], 'tax_percent')); // 2.5% + 2.5%
        $this->assertSame([1000.0, 1599.0, null], [$bill['items'][0]['rate'], $bill['items'][0]['mrp'], $bill['items'][0]['selling_price']]);
        $this->assertSame(2.0, $bill['items'][1]['quantity']); // From its rate and amount.
        $this->assertTrue($bill['totals']['adds_up']);
    }

    public function test_rates_that_include_gst_are_shown_before_gst(): void
    {
        config()->set('services.gemini.key', 'k');
        Http::fake(fn () => $this->gemini(['items' => [['description' => 'Steel Bowl', 'quantity' => 10, 'rate' => 118, 'amount' => 1180]],
            'tax' => ['cgst' => 90, 'sgst' => 90], 'totals' => ['grand_total' => 1180]]));

        $result = app(InvoiceOcrService::class)->extract($this->photo());
        $this->assertSame([100.0, 18.0], [$result['invoice']['items'][0]['rate'], $result['invoice']['items'][0]['tax_percent']]);
        $this->assertSame(118.0, $result['invoice']['items'][0]['rate_with_gst']);
        $this->assertContains('gst_included', array_column($result['warnings'], 'code'));
        $this->assertSame(1180.0, $result['invoice']['totals']['grand_total']);
    }

    public function test_a_model_that_is_used_up_or_refuses_an_option_does_not_stop_the_reading(): void
    {
        config()->set('services.gemini.key', 'k');
        $asked = [];
        Http::fake(function ($request) use (&$asked) {
            $plain = ! isset($request->data()['generationConfig']['responseJsonSchema']);
            $asked[] = (preg_match('/models\/([^:]+)/', $request->url(), $m) ? $m[1] : '').($plain ? ' plain' : '');

            return match (count($asked)) {
                1 => Http::response(['error' => ['message' => 'Quota exceeded']], 429),
                2 => Http::response(['error' => ['message' => 'Unknown name "mediaResolution"']], 400),
                default => $this->gemini(['items' => $this->rows(1, 2)]),
            };
        });

        $this->assertCount(2, app(InvoiceOcrService::class)->extract($this->photo())['invoice']['items']);
        $this->assertSame(['gemini-3.8-flash', 'gemini-3.6-flash', 'gemini-3.6-flash plain'], $asked);
    }

    public function test_it_says_why_a_bill_could_not_be_read(): void
    {
        config()->set('services.gemini.key', 'k');
        $answer = Http::response(['error' => ['message' => 'API key not valid. Please pass a valid API key.']], 400);
        Http::fake(function () use (&$answer) {
            return $answer;
        });
        $message = function () {
            try {
                app(InvoiceOcrService::class)->extract($this->photo());
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            return '';
        };

        $this->assertStringContainsString('Google Gemini: the key was refused', $message());
        Http::assertSentCount(1); // Another model would refuse it too.
        $answer = $this->gemini(['items' => []], 'MAX_TOKENS');
        $this->assertStringContainsString('too many rows for one photo', $message());
    }

    public function test_when_the_first_service_fails_the_next_one_reads_the_bill_and_the_user_is_told(): void
    {
        config()->set(['services.gemini.key' => 'k', 'services.openai.key' => 'o']);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([], 503),
            'api.openai.com/*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['items' => $this->rows(1, 2)])]]]]),
        ]);

        $result = app(InvoiceOcrService::class)->extract(UploadedFile::fake()->createWithContent('bill.pdf', '%PDF-1.4 scanned'));
        $this->assertSame('openai-gpt-6-luna', $result['ocr_engine']);
        $this->assertStringContainsString('Another service read this bill', $result['warnings'][0]['message']);
        Http::assertSent(fn ($request) => ($request->data()['messages'][0]['content'][0]['type'] ?? '') === 'file');
    }

    public function test_without_a_service_no_bill_is_invented_whatever_the_file_is_called(): void
    {
        Http::fake();
        Sanctum::actingAs($this->owner());

        $this->post('/api/v1/invoice-ai/extract', ['file' => $this->photo('sample_invoice.jpg')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('success', false)->assertJsonMissingPath('invoice');
        Http::assertNothingSent();
    }

    public function test_the_page_sends_every_photo_of_the_bill_and_the_shop_is_named_as_the_buyer(): void
    {
        config()->set('services.gemini.key', 'k');
        Http::fake(fn () => $this->gemini(['items' => $this->rows(1, 2)]));
        Sanctum::actingAs($this->owner());
        $send = fn (int $count) => $this->post('/api/v1/invoice-ai/extract', ['files' => array_map(fn ($n) => $this->photo("$n.jpg"), range(1, $count))], ['Accept' => 'application/json']);

        $send(2)->assertOk()->assertJsonPath('pages', 2);
        Http::assertSent(fn ($request) => str_contains($this->prompt($request), 'given to the shop "Main Store"'));
        $send(7)->assertStatus(422);
    }

    public function test_a_line_takes_the_stores_product_only_when_the_name_is_the_same(): void
    {
        config()->set('services.gemini.key', 'k');
        Sanctum::actingAs($owner = $this->owner());
        $product = fn (string $name, string $code, array $more = []) => Product::create(['company_id' => $owner->store_id, 'name' => $name, 'code' => $code, 'barcode' => $code,
            'unit' => 'Pcs', 'cost_price' => 10, 'selling_price' => 90, 'mrp' => 99, 'is_active' => true, ...$more]);
        $big = $product('13 Round Tray', 'P1');
        $small = $product('Round Tray', 'P2');
        $product('Old Bowl', 'P3', ['is_active' => false]);
        $product('Tray', 'P4', ['company_id' => Store::create(['name' => 'Another Shop', 'code' => 'STR-002'])->id]);
        $size = tap((new ProductVariant)->forceFill(['product_id' => $small->id, 'store_id' => $owner->store_id, 'sku' => 'RT-S', 'barcode' => 'RT-S']))->save();
        Http::fake(fn () => $this->gemini(['items' => array_map(fn ($name) => ['description' => $name, 'quantity' => 1, 'rate' => 10, 'amount' => 10],
            ['ROUND  TRAY', '13 ROUND-TRAY', 'TRAY', 'P1', 'OLD BOWL'])]));

        $items = $this->post('/api/v1/invoice-ai/extract', ['file' => $this->photo()], ['Accept' => 'application/json'])->assertOk()->json('invoice.items');
        $this->assertSame([$small->id, $big->id, null, $big->id, null], array_map(fn ($item) => $item['product']['id'] ?? null, $items));
        $this->assertSame([['id' => $size->id, 'label' => 'RT-S']], $items[0]['product']['sizes']);
        $this->assertEquals(90, $items[0]['product']['selling_price']);
    }

    public function test_it_extracts_invoice_fields_through_the_hosted_ocr_provider(): void
    {
        config()->set('ocr_space.key', 'test-key');
        config()->set('ocr_space.endpoint', 'https://api.ocr.space/parse/image');
        Http::fake(['https://api.ocr.space/*' => Http::response(['IsErroredOnProcessing' => false, 'ParsedResults' => [['ParsedText' => implode("\n", [
            'ABC TRADERS', 'Tax Invoice', 'Invoice No: INV-10245', 'Date: 22/08/2026', 'GSTIN: 33ABCDE1234F1Z5',
            'Description Qty Rate Amount', 'Product A 10 10,473.20 1,04,732.00', '11 PLATE SET 2 500 1000',
            'Subtotal 1,05,732.00', 'CGST 9% 9,515.88', 'SGST 9% 9,515.88', 'Grand Total 1,24,763.76',
        ])]]])]);

        $result = app(InvoiceOcrService::class)->extract($this->photo('invoice.jpg', 3000, 4000));

        $this->assertTrue($result['success']);
        $this->assertSame('ocr.space-engine-3', $result['ocr_engine']);
        $this->assertSame('ABC TRADERS', $result['invoice']['supplier']['name']);
        $this->assertSame('33ABCDE1234F1Z5', $result['invoice']['supplier']['gstin']);
        $this->assertSame('INV-10245', $result['invoice']['invoice']['number']);
        $this->assertSame('2026-08-22', $result['invoice']['invoice']['date']);
        $this->assertSame([['Product A', 10.0, 10473.2, 18.0], ['11 PLATE SET', 2.0, 500.0, 18.0]],
            array_map(fn ($i) => [$i['description'], $i['quantity'], $i['rate'], $i['tax_percent']], $result['invoice']['items']));
        $this->assertSame(124763.76, $result['invoice']['totals']['grand_total']);
        Http::assertSent(fn ($request) => $request->hasHeader('apikey', 'test-key'));
    }

    private function owner(): User
    {
        $store = Store::create(['name' => 'Main Store', 'code' => 'STR-001']);

        return User::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.com', 'password' => 'secret123',
            'role' => 'admin', 'store_id' => $store->id, 'is_active' => true]);
    }
}
