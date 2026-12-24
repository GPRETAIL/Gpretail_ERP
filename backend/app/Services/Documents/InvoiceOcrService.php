<?php

namespace App\Services\Documents;

use App\Exceptions\InvoiceUnreadableException;
use App\Http\Controllers\Api\V1\Warehouse\InvoiceAiController;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Reads a supplier's bill, given as one or more photos or PDFs, with the first reading service that has a key:
 * Google Gemini, OpenAI, Space OCR, then OCR.space. The two AIs look at the photo itself; the two OCR services return
 * text that InvoiceTextParser goes through. InvoiceFigures checks every result, and a page whose figures do not add up,
 * or that was photographed sideways, is read a second time.
 *
 * It never makes up a bill: when nothing can read it, it says why.
 */
class InvoiceOcrService
{
    /** The page waits 180 seconds for an answer; everything here ends before that. */
    private const SECONDS = 160;

    private const GEMINI_MODELS = ['gemini-3.8-flash', 'gemini-3.6-flash', 'gemini-3.5-flash-lite'];

    private const OPENAI_MODELS = ['gpt-6-luna', 'gpt-4o-mini'];

    private float $startedAt = 0;

    /**
     * @param  UploadedFile|list<UploadedFile>  $files  Every photo or PDF of ONE bill.
     * @param  array{name?: ?string, gstin?: ?string}  $shop  The shop that bought the goods: never the supplier.
     */
    public function extract(UploadedFile|array $files, array $shop = []): array
    {
        $files = is_array($files) ? $files : [$files];
        $this->startedAt = microtime(true);
        $failures = [];

        foreach ($this->engines($shop) as [$name, $key, $read]) {
            if ($key === '') {
                continue;
            }
            try {
                [$engine, $pages, $text] = $read($files, $key);
            } catch (Throwable $e) {
                report($e);
                $failures[] = $name.': '.$this->reason($e);

                continue;
            }

            return $this->result($engine, $pages, $text, $shop, $failures);
        }

        if ($failures !== []) {
            throw new InvoiceUnreadableException('The bill could not be read. '.implode(' ', $failures));
        }
        // No service is set up. A PDF made by a computer may still hold its text.
        $texts = array_filter(array_map($this->pdfText(...), $files), fn ($text) => $text !== '');
        if (count($texts) === count($files)) {
            return $this->result('pdf-text', array_map(InvoiceTextParser::parse(...), array_values($texts)), implode("\n", $texts), $shop, []);
        }

        throw new InvoiceUnreadableException('No AI reading service is set up, so photos cannot be read. An admin can add a Google Gemini key with the "AI service" button on the AI Purchase Invoice page.');
    }

    /** The Gemini models to try, the configured one first unless Google has shut it down. */
    public static function geminiModels(): array
    {
        return self::models((string) config('services.gemini.model'), self::GEMINI_MODELS, '/^gemini-(1\.|2\.0|pro)/');
    }

    /** gpt-4o-mini misreads small print and closes on 14 January 2027: only a last resort. */
    public static function openAiModels(): array
    {
        return self::models((string) config('services.openai.model'), self::OPENAI_MODELS, '/^gpt-4/');
    }

    private static function models(string $configured, array $known, string $old): array
    {
        return array_values(array_unique($configured === '' || preg_match($old, $configured) ? $known : [$configured, ...$known]));
    }

    /** @return list<array{string, string, Closure}> */
    private function engines(array $shop): array
    {
        $key = InvoiceAiController::resolveStoredApiKey(...);

        return [
            ['Google Gemini', $key('gemini_api_key', 'services.gemini.key', 'GEMINI_API_KEY'),
                fn (array $files, string $key) => $this->look($files, $shop, self::geminiModels(), 'google-', fn (Pool $pool, string $model, array $job, bool $plain) => $this->askGemini($pool, $key, $model, $job, $plain))],
            ['OpenAI', $key('openai_api_key', 'services.openai.key', 'OPENAI_API_KEY'),
                fn (array $files, string $key) => $this->look($files, $shop, self::openAiModels(), 'openai-', fn (Pool $pool, string $model, array $job, bool $plain) => $this->askOpenAi($pool, $key, $model, $job, $plain))],
            ['Space OCR', $key('space_ocr_api_key', 'services.space_ocr.key', 'SPACE_OCR_API_KEY'),
                fn (array $files, string $key) => $this->readText('space-ocr', $files, fn (UploadedFile $file) => $this->spaceOcr($file, $key))],
            ['OCR.space', $key('ocr_space_api_key', 'ocr_space.key', 'OCR_SPACE_API_KEY'),
                fn (array $files, string $key) => $this->readText('ocr.space-engine-3', $files, fn (UploadedFile $file) => $this->ocrSpace($file, $key))],
        ];
    }

    private function result(string $engine, array $pages, string $text, array $shop, array $failures): array
    {
        $bill = InvoiceFigures::bill(array_map(InvoiceFigures::page(...), $pages), $shop);
        $warnings = $bill['warnings'];
        unset($bill['warnings']);
        if ($failures !== []) {
            array_unshift($warnings, ['code' => 'engine', 'message' => 'Another service read this bill, so check it closely. '.implode(' ', $failures)]);
        }

        return ['success' => true, 'ocr_engine' => $engine, 'pages' => count($pages), 'text' => $text, 'warnings' => $warnings, 'invoice' => $bill];
    }

    // ── AIs that look at the photo ────────────────────────────────────────────

    /**
     * Every photo is read on its own, all at the same time: a long bill takes no longer than its longest page, and the
     * AI has only one page's rows to keep apart.
     *
     * @param  Closure(Pool, string, array, bool): mixed  $ask
     * @return array{string, list<array>, string}
     */
    private function look(array $files, array $shop, array $models, string $label, Closure $ask): array
    {
        $jobs = [];
        foreach ($files as $i => $file) {
            $jobs[$i] = InvoiceImage::prepare($file) + ['name' => $file->getClientOriginalName(), 'prompt' => InvoicePrompt::read($i + 1, count($files), $shop)];
        }

        $pages = [];
        $used = $models[0];
        $error = null;
        foreach ($models as $model) {
            $left = array_diff_key($jobs, $pages);
            if ($left === [] || $this->secondsLeft() < 15) {
                break;
            }
            $used = $model;
            foreach ($this->answers($model, $left, $ask) as $i => $answer) {
                if ($answer instanceof Throwable) {
                    if ($this->keyRefused($answer)) {
                        throw $answer; // The same for every model.
                    }
                    $error = $answer;
                } else {
                    $pages[$i] = InvoiceFigures::page($answer);
                }
            }
        }
        if (count($pages) < count($jobs)) {
            throw $error ?? new RuntimeException('It took too long. Try again, or read fewer photos at once.');
        }

        // Read again, upright, what was sideways or does not add up; keep the better reading. Once more when the photo
        // turned out to be upside down: an AI that sees a sideways page may name the wrong way to turn it.
        $turned = array_fill_keys(array_keys($jobs), 0);
        $latest = $pages;
        for ($round = 1; $round <= 2 && $this->secondsLeft() > 40; $round++) {
            $again = [];
            foreach ($latest as $i => $page) {
                $turn = ((int) round((int) ($page['turn_clockwise'] ?? 0) / 90) * 90 % 360 + 360) % 360;
                $problems = InvoiceFigures::pageProblems($pages[$i]);
                if ($round === 1 ? $turn !== 0 || $problems !== [] : $turn !== 0 && $problems !== []) {
                    $turned[$i] = ($turned[$i] + $turn) % 360;
                    $again[$i] = ($turned[$i] !== 0 ? InvoiceImage::prepare($files[$i], $turned[$i]) : []) + ['prompt' => InvoicePrompt::readAgain($jobs[$i]['prompt'], $problems)] + $jobs[$i];
                }
            }
            $latest = [];
            foreach ($again === [] ? [] : $this->answers($used, $again, $ask) as $i => $answer) {
                if ($answer instanceof Throwable) {
                    continue; // The first reading stands.
                }
                $latest[$i] = InvoiceFigures::page($answer);
                if ($this->isBetter($latest[$i], $pages[$i])) {
                    $pages[$i] = $latest[$i];
                }
            }
        }
        ksort($pages);

        return [$label.$used, array_values($pages), ''];
    }

    private function isBetter(array $second, array $first): bool
    {
        if (count($second['items']) < count($first['items']) && InvoiceFigures::pageProblems($first) === []) {
            return false;
        }

        return count(InvoiceFigures::pageProblems($second)) <= count(InvoiceFigures::pageProblems($first));
    }

    /** @return array<int, array|Throwable> Each page's answer, or why there is none. */
    private function answers(string $model, array $jobs, Closure $ask): array
    {
        $send = fn (array $jobs, bool $plain) => Http::pool(function (Pool $pool) use ($jobs, $ask, $model, $plain) {
            foreach ($jobs as $i => $job) {
                $ask($pool, $model, ['page' => (string) $i] + $job, $plain);
            }
        });
        $responses = $send($jobs, false);
        // A model that does not know one of the newer options refuses the request: ask again without them.
        $refused = array_filter($jobs, fn ($i) => ($r = $responses[$i] ?? null) instanceof Response && $r->status() === 400 && ! $this->keyRefused($r->toException()), ARRAY_FILTER_USE_KEY);
        if ($refused !== []) {
            $responses = array_replace($responses, $send($refused, true));
        }

        $answers = [];
        foreach (array_keys($jobs) as $i) {
            $response = $responses[$i] ?? null;
            try {
                if (! $response instanceof Response) {
                    throw $response instanceof Throwable ? $response : new RuntimeException('It did not answer.');
                }
                $response->throw();
                $answers[$i] = $this->json($response->json() ?? []);
            } catch (Throwable $e) {
                $answers[$i] = $e;
            }
        }

        return $answers;
    }

    private function askGemini(Pool $pool, string $key, string $model, array $job, bool $plain): void
    {
        $picture = ['inline_data' => ['mime_type' => $job['mime'], 'data' => base64_encode($job['bytes'])]];
        $settings = ['responseMimeType' => 'application/json'];
        $schema = '';
        if ($plain) {
            $schema = "\n\nAnswer with JSON only, in this JSON Schema:\n".json_encode(InvoicePrompt::schema());
        } else {
            $settings += ['responseJsonSchema' => InvoicePrompt::schema(), 'maxOutputTokens' => 65536, 'thinkingConfig' => ['thinkingLevel' => 'low']];
            if ($job['mime'] !== 'application/pdf') {
                $picture['media_resolution'] = ['level' => 'MEDIA_RESOLUTION_ULTRA_HIGH']; // Small print on a full page.
            }
        }
        // The key goes in a header: in the address it would end up in error logs.
        $pool->as($job['page'])->withHeaders(['x-goog-api-key' => $key])->connectTimeout(10)->timeout($this->timeout())
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'contents' => [['role' => 'user', 'parts' => [$picture, ['text' => $job['prompt'].$schema]]]],
                'generationConfig' => $settings,
            ]);
    }

    private function askOpenAi(Pool $pool, string $key, string $model, array $job, bool $plain): void
    {
        $data = "data:{$job['mime']};base64,".base64_encode($job['bytes']);
        $picture = $job['mime'] === 'application/pdf'
            ? ['type' => 'file', 'file' => ['filename' => 'bill.pdf', 'file_data' => $data]]
            : ['type' => 'image_url', 'image_url' => ['url' => $data, 'detail' => 'high']];
        $pool->as($job['page'])->withToken($key)->connectTimeout(10)->timeout($this->timeout())
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'messages' => [['role' => 'user', 'content' => [$picture,
                    ['type' => 'text', 'text' => $job['prompt'].($plain ? "\n\nAnswer with JSON only, in this JSON Schema:\n".json_encode(InvoicePrompt::schema()) : '')]]]],
                'response_format' => $plain ? ['type' => 'json_object']
                    : ['type' => 'json_schema', 'json_schema' => ['name' => 'purchase_bill', 'strict' => true, 'schema' => InvoicePrompt::schema()]],
            ]);
    }

    /** The bill inside a Gemini or OpenAI answer. */
    private function json(array $answer): array
    {
        $candidate = $answer['candidates'][0] ?? $answer['choices'][0] ?? null;
        if ($candidate === null) {
            throw new RuntimeException('It refused to read this photo.');
        }
        $ended = strtoupper((string) ($candidate['finishReason'] ?? $candidate['finish_reason'] ?? 'STOP'));
        if (in_array($ended, ['MAX_TOKENS', 'LENGTH'], true)) {
            throw new RuntimeException('This page has too many rows for one photo. Photograph it in two parts.');
        }
        $text = $candidate['message']['content'] ?? implode('', array_map(
            fn ($part) => empty($part['thought']) ? (string) ($part['text'] ?? '') : '', $candidate['content']['parts'] ?? []));
        $bill = json_decode(trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim((string) $text))), true);
        if (! is_array($bill)) {
            throw new RuntimeException($ended === 'STOP' ? 'Its answer could not be understood.' : 'It refused to read this photo.');
        }

        return $bill;
    }

    // ── OCR services that return text ─────────────────────────────────────────

    /** @param Closure(UploadedFile): string $read */
    private function readText(string $engine, array $files, Closure $read): array
    {
        $texts = array_map($read, $files);

        return [$engine, array_map(InvoiceTextParser::parse(...), $texts), implode("\n\n", $texts)];
    }

    private function spaceOcr(UploadedFile $file, string $key): string
    {
        $text = (string) Http::timeout($this->timeout())->withToken($key)
            ->post((string) config('services.space_ocr.endpoint', 'https://api.space-ocr.com/ocr/markdown'),
                ['image' => base64_encode(InvoiceImage::prepare($file)['bytes']), 'imageType' => 'base64'])
            ->throw()->json('data.values.markdown');

        return trim($text) !== '' ? $text : throw new RuntimeException('It found no text on the photo.');
    }

    private function ocrSpace(UploadedFile $file, string $key): string
    {
        // Its free plan takes files up to 1 MB: a phone photo has to be made smaller first.
        $page = InvoiceImage::prepare($file, 0, 1_000_000);
        $pdf = $page['mime'] === 'application/pdf';
        $answer = (array) Http::timeout($this->timeout())->connectTimeout((int) config('ocr_space.connect_timeout', 10))
            ->withHeaders(['apikey' => $key])->attach('file', $page['bytes'], $pdf ? 'bill.pdf' : 'bill.jpg')
            ->post((string) config('ocr_space.endpoint', 'https://api.ocr.space/parse/image'), [
                'isTable' => 'true', 'OCREngine' => '3', 'detectOrientation' => 'true', 'scale' => 'true', 'filetype' => $pdf ? 'PDF' : 'JPG',
            ])->throw()->json();
        if (! empty($answer['IsErroredOnProcessing'])) {
            throw new RuntimeException(implode(' ', (array) ($answer['ErrorMessage'] ?? 'It could not read the photo.')));
        }
        $text = implode("\n", array_filter(array_map(fn ($part) => trim((string) ($part['ParsedText'] ?? '')), $answer['ParsedResults'] ?? [])));

        return $text !== '' ? $text : throw new RuntimeException('It found no text on the photo.');
    }

    /** The text inside a simple, uncompressed PDF; '' for photos and scans. */
    private function pdfText(UploadedFile $file): string
    {
        if (! InvoiceImage::isPdf($file) || ! preg_match_all('/\((.*?)(?<!\\\\)\)\s*Tj/s', (string) file_get_contents($file->getRealPath()), $m)) {
            return '';
        }

        return trim(implode("\n", $m[1]));
    }

    // ── Time and errors ───────────────────────────────────────────────────────

    private function secondsLeft(): int
    {
        return max(0, self::SECONDS - (int) (microtime(true) - $this->startedAt));
    }

    private function timeout(): int
    {
        return max(10, min(110, $this->secondsLeft()));
    }

    private function keyRefused(?Throwable $e): bool
    {
        return $e instanceof RequestException
            && (in_array($e->response->status(), [401, 403], true) || ($e->response->status() === 400 && stripos($e->response->body(), 'api key') !== false));
    }

    /** Why a service failed, in words for the person at the counter. */
    private function reason(Throwable $e): string
    {
        return match (true) {
            $this->keyRefused($e) => 'the key was refused. Check it under "AI service".',
            $e instanceof ConnectionException => 'it could not be reached, or took too long.',
            $e instanceof RequestException => match (true) {
                $e->response->status() === 429 => 'its limit for now is used up. Wait a minute and try again.',
                $e->response->status() >= 500 => 'it is busy. Try again in a minute.',
                default => 'it did not accept the photo (error '.$e->response->status().').',
            },
            default => lcfirst($e->getMessage()),
        };
    }
}
