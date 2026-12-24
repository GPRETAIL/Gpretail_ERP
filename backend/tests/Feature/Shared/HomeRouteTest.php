<?php

namespace Tests\Feature\Shared;

// use Illuminate\Foundation\Testing\RefreshDatabase;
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
        file_put_contents($this->public.'/index.html', '<html><body>app</body></html>');
        $this->app->usePublicPath($this->public);
    }

    protected function tearDown(): void
    {
        unlink($this->public.'/index.html');
        rmdir($this->public);
        parent::tearDown();
    }

    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    public function test_a_file_that_is_not_there_is_not_found_but_every_app_page_opens(): void
    {
        foreach (['/no-such-file.txt', '/sitemap.xml', '/assets/old-build-1a2b3c4d.js', '/.well-known/mcp/server-card.json'] as $file) {
            $this->get($file)->assertNotFound();
        }
        foreach (['/login', '/app', '/warehouse/invoice/ai-import', '/index.html'] as $page) {
            $this->get('https://shop.example.test'.$page)->assertOk()
                ->assertHeader('Link', '<https://shop.example.test/>; rel="canonical", </llms.txt>; rel="alternate"; type="text/plain"');
        }
    }
}
