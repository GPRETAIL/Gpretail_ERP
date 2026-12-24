<?php

namespace Tests\Feature\Shared;

use App\Http\Controllers\WebAppController;
use Tests\TestCase;

class HomeRouteTest extends TestCase
{
    private string $public;

    protected function setUp(): void
    {
        parent::setUp();
        // The built page is made by each release and is not in the repository.
        $this->public = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('vynerix-public-', true);
        mkdir($this->public);
        file_put_contents($this->public.'/index.html', '<html><head></head><body>app</body></html>');
        $this->app->usePublicPath($this->public);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->public.'/*'));
        rmdir($this->public);
        parent::tearDown();
    }

    public function test_the_first_page_carries_this_sites_own_address(): void
    {
        $page = $this->get('https://shop.example.test/')->assertOk()->assertHeader('Content-Security-Policy')
            ->assertHeader('Link', '<https://shop.example.test/>; rel="canonical", </llms.txt>; rel="alternate"; type="text/plain"')
            ->assertSee('<link rel="canonical" href="https://shop.example.test/" /></head>', false)->assertSee('app</body>', false);
        $this->assertStringContainsString('no-cache', $page->headers->get('Cache-Control'));
        // The service worker looks its saved page up without an Accept header. "Vary: Accept" would hide it: a blank page offline.
        $this->assertStringNotContainsStringIgnoringCase('accept', implode(',', $page->headers->all('Vary')));

        $this->withHeader('If-None-Match', $page->headers->get('ETag'))->get('https://shop.example.test/')->assertStatus(304);
    }

    public function test_a_file_that_is_not_there_is_not_found_but_every_app_page_opens(): void
    {
        foreach (['/no-such-file.txt', '/assets/old-build-1a2b3c4d.js', '/.well-known/mcp/server-card.json'] as $file) {
            $this->get($file)->assertNotFound()->assertDontSee('app</body>', false);
        }
        foreach (['/login', '/app', '/app/sales', '/hr', '/warehouse/invoice/ai-import', '/index.html'] as $page) {
            $this->get($page)->assertOk()->assertSee('app</body>', false);
        }
    }

    public function test_an_address_the_app_does_not_have_answers_404_and_still_shows_the_app(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertSee('app</body>', false);
    }

    public function test_the_list_of_pages_matches_the_web_apps_routes(): void
    {
        $source = '';
        foreach (['routes.jsx', 'App.jsx'] as $file) {
            $source .= file_get_contents(base_path('../frontend/src/app/'.$file));
        }
        preg_match_all('#\bpath(?:: ?|=)"/([a-z][a-z-]*)#', $source, $found);
        $routes = array_unique($found[1]);

        $this->assertGreaterThan(15, count($routes), 'The routes were not read from frontend/src/app.');
        $this->assertSame([], array_values(array_diff($routes, WebAppController::PAGES)), 'Add these to WebAppController::PAGES.');
    }

    public function test_robots_and_sitemap_name_this_site(): void
    {
        $robots = $this->get('https://shop.example.test/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('Sitemap: https://shop.example.test/sitemap.xml')->assertSee('Content-Signal: search=yes, ai-train=no');
        $this->assertStringContainsString('no-cache', $robots->headers->get('Cache-Control'));

        $sitemap = $this->get('https://shop.example.test/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $this->assertSame('https://shop.example.test/', (string) simplexml_load_string($sitemap->getContent())->url->loc);
    }

    public function test_an_ai_tool_that_asks_for_markdown_gets_the_short_description(): void
    {
        copy(base_path('public/llms.txt'), $this->public.'/llms.txt');

        $this->withHeader('Accept', 'text/markdown, text/html;q=0.8')->get('/')->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')->assertSee('# Vynerix ERP');
        $this->withHeader('Accept', 'text/html,*/*;q=0.8')->get('/')->assertOk()->assertSee('app</body>', false);
    }
}
