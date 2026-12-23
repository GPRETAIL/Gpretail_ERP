<?php

namespace Tests\Feature\Settings;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PrinterConnectorDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_connector_download_can_install_node_itself(): void
    {
        $store = Store::create(['name' => 'Main', 'code' => 'PRN-'.Str::random(8)]);
        Sanctum::actingAs(User::factory()->create(['username' => 'owner-'.Str::random(5), 'role' => 'admin', 'store_id' => $store->id, 'is_active' => true]));

        $response = $this->get('https://shop.example.com/api/local-printer-service/installer')->assertOk();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $this->assertNotFalse($zip->locateName('install_node.ps1'));
        $this->assertStringContainsString('Vynerix', $zip->getFromName('README.md'));
        $this->assertDoesNotMatchRegularExpression('/GP Retail/i', $zip->getFromName('README.md').$zip->getFromName('server.js').$zip->getFromName('run.bat'));
        foreach (['install_autostart.bat', 'run.bat', 'start_background.bat'] as $script) {
            $this->assertStringContainsString('install_node.ps1', $zip->getFromName($script), $script);
        }
        // The connector trusts the website it was downloaded from.
        $this->assertContains('https://shop.example.com', json_decode($zip->getFromName('trusted_sites.json'), true)['origins']);
        $zip->close();
    }
}
