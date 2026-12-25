<?php

namespace Tests\Feature\Settings;

use App\Models\Store;
use App\Models\User;
use App\Services\Backup\NightlyCopy;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** The nightly copy of the whole database. The dump program itself needs MariaDB, so a small script stands in for it. */
class NightlyCopyTest extends TestCase
{
    use RefreshDatabase;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = storage_path('framework/testing/nightly-'.bin2hex(random_bytes(4)));
        File::makeDirectory($this->folder.'/app/private', 0700, true);
        $this->app->useStoragePath($this->folder);
        config(['app.url' => 'https://shop.example.test', 'backup.nightly.enabled' => true, 'backup.nightly.password' => 'night-secret', 'backup.nightly.keep' => 2]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    /** The real service, with the dump program and the outside storage replaced. */
    private function copyWith(string $sql = 'CREATE TABLE bills;'): NightlyCopy
    {
        $copy = new class($sql) extends NightlyCopy
        {
            public function __construct(private readonly string $sql) {}

            protected function dump(string $sql): void
            {
                if ($this->sql === '') {
                    throw new RuntimeException('The database could not be copied: no answer.');
                }
                file_put_contents($sql, $this->sql);
            }

            protected function offsiteDisk(): Filesystem
            {
                return Storage::disk('outside');
            }
        };
        $this->app->instance(NightlyCopy::class, $copy);

        return $copy;
    }

    private function offsite(): void
    {
        Storage::fake('outside');
        config(['backup.nightly.offsite' => ['endpoint' => 'https://storage.example.test', 'region' => 'x', 'bucket' => 'b', 'key' => 'k', 'secret' => 's', 'keep' => 2]]);
    }

    public function test_the_copy_opens_only_with_its_password_and_the_newest_ones_are_kept(): void
    {
        $this->copyWith();
        foreach (['2026-12-20', '2026-12-21', '2026-12-22'] as $day) {
            $this->travelTo($day.' 20:00:00'); // 1:30 am on the next day in India.
            $this->artisan('backups:nightly-copy')->expectsOutputToContain('only on this server')->assertSuccessful();
        }

        $files = array_map('basename', glob($this->folder.'/app/private/nightly/*') ?: []);
        $this->assertSame(['state.json', 'vynerix-shop.example.test-2026-12-22.zip', 'vynerix-shop.example.test-2026-12-23.zip'], $files, 'No plain copy and no login file is left');

        $zip = new ZipArchive;
        $zip->open($this->folder.'/app/private/nightly/vynerix-shop.example.test-2026-12-23.zip');
        $this->assertFalse(@$zip->getFromName('database.sql'));
        $zip->setPassword('night-secret');
        $this->assertSame('CREATE TABLE bills;', $zip->getFromName('database.sql'));
        $zip->close();
    }

    public function test_the_copy_goes_to_the_outside_storage_but_never_without_a_password(): void
    {
        $this->offsite();
        $this->copyWith();
        config(['backup.nightly.password' => null]);
        $this->artisan('backups:nightly-copy')->expectsOutputToContain('Set BACKUP_NIGHTLY_PASSWORD first')->assertFailed();
        $this->assertSame([], Storage::disk('outside')->allFiles());

        config(['backup.nightly.password' => 'night-secret']);
        foreach (['2026-12-20', '2026-12-21', '2026-12-22'] as $day) {
            $this->travelTo($day);
            $this->artisan('backups:nightly-copy')->expectsOutputToContain('and to the outside storage')->assertSuccessful();
        }
        $this->assertSame(['nightly/shop.example.test/vynerix-shop.example.test-2026-12-21.zip', 'nightly/shop.example.test/vynerix-shop.example.test-2026-12-22.zip'],
            Storage::disk('outside')->allFiles());
    }

    public function test_a_failed_copy_keeps_the_last_good_one_and_the_page_says_so(): void
    {
        $store = Store::create(['name' => 'Night shop', 'code' => 'NGT', 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['username' => 'night-admin', 'role' => 'admin', 'store_id' => $store->id]));
        $this->copyWith();
        $this->artisan('backups:nightly-copy')->assertSuccessful();
        $this->getJson('/api/backups/overview')->assertOk()->assertJsonPath('data.nightlyCopy.failed', false)->assertJsonPath('data.nightlyCopy.offsite', false);

        $this->travel(1)->days();
        $this->copyWith('');
        $this->artisan('backups:nightly-copy')->expectsOutputToContain('could not be copied')->assertFailed();
        $this->assertCount(1, glob($this->folder.'/app/private/nightly/*.zip') ?: []);
        $page = $this->getJson('/api/backups/overview')->assertOk()->assertJsonPath('data.nightlyCopy.failed', true);
        $this->assertStringNotContainsString('night-secret', $page->getContent());
        $this->assertNotNull($page->json('data.nightlyCopy.copied_at'));
    }

    public function test_it_is_on_the_server_schedule_and_needs_a_real_database(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('backups:nightly-copy')->assertSuccessful();
        if (config('database.default') === 'sqlite') {
            $this->artisan('backups:nightly-copy')->expectsOutputToContain('needs a MariaDB or MySQL database')->assertFailed();
        }
    }
}
