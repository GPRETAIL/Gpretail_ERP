<?php

namespace Tests\Feature\Security;

use App\Models\PlatformActivation;
use App\Models\Store;
use App\Models\SyncOutboxEvent;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Services\Backup\ScheduledBackupRunner;
use App\Services\Messaging\MessagingSettings;
use App\Services\Platform\PlatformPushClient;
use App\Services\Security\AppKeyChange;
use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReplaceAppKeyTest extends TestCase
{
    use RefreshDatabase;

    private string $folder;

    private string $oldKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'key-change-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->folder);
        // Its own folder: Storage::fake() uses one that a test run beside this one empties.
        config(['filesystems.disks.local.root' => $this->folder.'/private']);
        Storage::forgetDisk('local');
        $this->app->useStoragePath($this->folder.'/storage');
        $this->app->useEnvironmentPath($this->folder);
        $this->app->loadEnvironmentFrom('.env');
        $this->oldKey = $this->newKey();
        // As on the main site: the names stand twice in the file, first empty, and the last one counts.
        $this->saveEnv("APP_NAME=Vynerix\nAPP_KEY=\nDB_PASSWORD=\nAPP_URL=https://shop.test\nDB_PASSWORD=\"kept as it is\"\nAPP_KEY={$this->oldKey}\nMAIL_HOST=mail.test\n");
        $this->rebuildConfig();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    public function test_every_saved_password_still_reads_after_the_key_is_replaced(): void
    {
        $store = $this->storeWithSecrets();
        $this->assertSame(['new' => 6, 'old' => 0, 'unreadable' => [], 'unknown' => [], 'started' => false, 'leftover' => false], app(AppKeyChange::class)->check());

        $this->replaceKey();

        $this->assertNotSame($this->oldKey, config('app.key'));
        $this->assertSame([], config('app.previous_keys'));
        $this->assertSecretsRead($store);
        // Nothing stored can be opened with the old key any more.
        $old = $this->encrypter($this->oldKey);
        $row = DB::table('stores')->where('id', $store->id)->first();
        $stored = [$row->einvoice_password, $row->gst_access_key, json_decode($row->backup_settings, true)['encryption_password_encrypted'],
            ...DB::table('system_configurations')->where('config_value', 'encrypted')->pluck('value'),
            Storage::disk('local')->get('config-backups/before.json.enc')];
        $this->assertCount(6, $stored);
        foreach ($stored as $value) {
            $this->assertFalse(rescue(fn () => $old->decryptString($value), false, false));
        }
        // The other values in the same JSON column are not touched.
        $this->assertSame('daily', json_decode($row->backup_settings, true)['schedule_frequency']);
    }

    /** The queue for the store's other server is kept encrypted inside a JSON column (EncryptedJson). */
    public function test_writes_waiting_for_the_other_server_are_converted_too(): void
    {
        $store = $this->storeWithSecrets();
        $row = ['store_id' => $store->id, 'method' => 'POST', 'path' => '/customers', 'headers' => [], 'status' => 'pending'];
        $event = SyncOutboxEvent::create([...$row, 'payload' => ['name' => 'Anbu / queue secret'], 'idempotency_key' => 'k1']);
        $empty = SyncOutboxEvent::create([...$row, 'payload' => null, 'idempotency_key' => 'k2']);
        $plain = SyncOutboxEvent::create([...$row, 'payload' => null, 'idempotency_key' => 'k3']);
        DB::table('sync_outbox')->where('id', $plain->id)->update(['payload' => '{"name":"saved before"}']);
        $check = app(AppKeyChange::class)->check();
        $this->assertSame([7, []], [$check['new'], $check['unknown']]);

        $this->step('start');
        $this->rebuildConfig();
        $before = json_decode(File::get(storage_path('key-change/values-before.json')), true);
        $this->assertCount(7, $before);
        $this->assertSame(json_decode(DB::table('sync_outbox')->where('id', $event->id)->value('payload')), $before["sync_outbox {$event->id} payload->"]);
        $this->assertSame('Anbu / queue secret', $event->fresh()->payload['name'], 'read while the change runs');
        $this->step('convert');
        // Queued by a web process that still had the old key.
        $late = SyncOutboxEvent::create([...$row, 'payload' => null, 'idempotency_key' => 'k4']);
        DB::table('sync_outbox')->where('id', $late->id)->update(['payload' => json_encode($this->encrypter($this->oldKey)->encryptString('{"name":"late"}'))]);
        $this->assertSame(1, app(AppKeyChange::class)->check()['old']);
        $this->step('finish');
        $this->rebuildConfig();

        $this->assertSame([['name' => 'Anbu / queue secret'], null, ['name' => 'saved before'], ['name' => 'late']],
            array_map(fn ($one) => $one->fresh()->payload, [$event, $empty, $plain, $late]));
        $this->assertSame(['old' => 0, 'unreadable' => [], 'unknown' => []], array_intersect_key(app(AppKeyChange::class)->check(), ['old' => 1, 'unreadable' => 1, 'unknown' => 1]));
        $this->assertSecretsRead($store);
    }

    public function test_an_encrypted_value_in_another_column_of_the_queue_is_still_reported(): void
    {
        $store = $this->storeWithSecrets();
        $event = SyncOutboxEvent::create(['store_id' => $store->id, 'method' => 'POST', 'path' => '/x', 'payload' => ['a' => 1], 'headers' => [], 'idempotency_key' => 'k1', 'status' => 'failed']);
        DB::table('sync_outbox')->where('id', $event->id)->update(['last_error' => Crypt::encryptString('hidden')]);

        $this->assertSame(['sync_outbox.last_error'], app(AppKeyChange::class)->check()['unknown']);
    }

    public function test_only_the_key_changes_in_the_settings_file(): void
    {
        $before = $this->env();
        $this->replaceKey();

        $this->assertSame(str_replace($this->oldKey, (string) config('app.key'), $before), $this->env());
        $this->assertStringNotContainsString($this->oldKey, $this->env());
        $this->assertSame([], File::files(storage_path('key-change')));
    }

    public function test_the_site_reads_and_saves_with_either_key_while_the_change_runs(): void
    {
        $store = $this->storeWithSecrets();
        $this->step('start');
        $this->rebuildConfig();
        $this->assertSecretsRead($store);
        $this->assertFileExists(storage_path('key-change/env-before'));
        $this->assertCount(6, json_decode(File::get(storage_path('key-change/values-before.json')), true));
        // Links to files on this disk are signed with the app key, and the old one still counts here.
        $this->assertSame([], Storage::disk('local')->allFiles('key-change'));

        $this->step('convert');
        $this->assertSecretsRead($store);
        // A web process that had not read the new settings yet saves one more value with the old key.
        DB::table('stores')->where('id', $store->id)->update(['gst_access_key' => $this->encrypter($this->oldKey)->encryptString('saved late')]);

        $this->artisan('security:replace-app-key finish')->expectsOutputToContain('1 values were saved in the meantime')->assertSuccessful();
        $this->rebuildConfig();
        $this->assertSame('saved late', $store->fresh()->gst_access_key);
    }

    public function test_a_registered_device_keeps_the_id_it_gets_notifications_by(): void
    {
        PlatformActivation::create(['company_code' => 'CMP-KEY', 'activated' => true, 'sync_token' => 'token', 'status' => 'active', 'deployment_id' => (string) Str::uuid()]);
        $user = fn (string $name) => User::create(['name' => $name, 'username' => $name, 'email' => $name.'@example.test', 'password' => 'Welcome123', 'role' => 'admin']);
        [$phone, $none] = [$user('phone'), $user('none')];
        DB::table('notification_devices')->insert(['user_id' => $phone->id, 'device_id' => (string) Str::uuid(), 'token_id' => 1]);
        $push = app(PlatformPushClient::class);
        [$phoneKey, $noneKey] = [$push->userKey($phone), $push->userKey($none)];

        $this->replaceKey();

        $this->assertSame($phoneKey, $push->userKey($phone));
        $this->assertSame($phoneKey, $push->contact($phone->fresh())['user_key']);
        $this->assertNotSame($noneKey, $push->userKey($none)); // No device to lose: it gets an id made with the new key.
    }

    public function test_it_waits_for_a_scheduled_backup_that_still_has_the_old_key(): void
    {
        $this->storeWithSecrets();
        $this->step('start');
        $this->rebuildConfig();
        $backup = Cache::lock(ScheduledBackupRunner::LOCK, 60);
        $this->assertTrue($backup->get());

        $this->artisan('security:replace-app-key convert')->expectsOutputToContain('A scheduled backup is running')->assertFailed();
        $this->artisan('security:replace-app-key finish')->expectsOutputToContain('A scheduled backup is running')->assertFailed();
        $this->assertFalse(Cache::lock(ScheduledBackupRunner::LOCK, 60)->get(), 'The running backup lost its lock.');
        $backup->release();
        $this->step('convert');
        $this->assertTrue(Cache::lock(ScheduledBackupRunner::LOCK, 60)->get(), 'The next backup cannot start.');
    }

    public function test_a_key_that_was_already_allowed_beside_the_old_one_goes_too(): void
    {
        $earlier = $this->newKey();
        $this->saveEnv($this->env()."APP_PREVIOUS_KEYS={$earlier}\n");
        $this->rebuildConfig();
        $store = $this->storeWithSecrets();
        DB::table('stores')->where('id', $store->id)->update(['gst_access_key' => $this->encrypter($earlier)->encryptString('gst secret')]);
        $this->artisan('security:replace-app-key check')->expectsOutputToContain('5 saved values use the current key, 1 use an earlier key')->assertSuccessful();

        $this->replaceKey();

        $this->assertSecretsRead($store);
        $this->assertStringNotContainsString($this->oldKey, $this->env());
        $this->assertStringNotContainsString($earlier, $this->env());
    }

    public function test_a_change_stopped_in_its_last_step_is_named_and_cleaned_up(): void
    {
        $store = $this->storeWithSecrets();
        $this->step('start');
        $copy = File::get(storage_path('key-change/env-before'));
        $this->rebuildConfig();
        $this->step('finish');
        $this->rebuildConfig();
        File::put(storage_path('key-change/env-before'), $copy); // Stopped before the copies were deleted.

        $this->artisan('security:replace-app-key check')->expectsOutputToContain('safety copies')->assertSuccessful();
        $this->replaceKey();

        $this->assertSame([], File::files(storage_path('key-change')));
        $this->assertSecretsRead($store);
    }

    public function test_a_database_error_does_not_print_what_was_saved(): void
    {
        $store = $this->storeWithSecrets();
        DB::table('stores')->where('id', $store->id)->update(['backup_settings' => json_encode(['oci_secret_access_key' => 'cloud secret', ...$store->backup_settings])]);
        $this->step('start');
        $this->rebuildConfig();
        DB::statement("CREATE TRIGGER no_change BEFORE UPDATE ON stores BEGIN SELECT RAISE(ABORT, 'not allowed today'); END");

        $this->withoutMockingConsoleOutput()->artisan('security:replace-app-key', ['step' => 'convert']);
        $printed = $this->app[Kernel::class]->output();

        $this->assertStringContainsString('not allowed today', $printed);
        $this->assertStringNotContainsString('cloud secret', $printed);
        $this->assertStringNotContainsString('update', strtolower($printed));
        $this->assertSecretsRead($store);
    }

    public function test_running_a_step_again_keeps_the_same_new_key(): void
    {
        $store = $this->storeWithSecrets();
        $this->step('start');
        $started = $this->env();
        $this->step('start');
        $this->assertSame($started, $this->env());

        $this->rebuildConfig();
        $this->step('convert');
        $this->artisan('security:replace-app-key convert')->expectsOutputToContain('0 saved values now use the new key')->assertSuccessful();
        $this->step('finish');
        $this->rebuildConfig();
        $this->assertSecretsRead($store);

        $this->artisan('security:replace-app-key finish')->expectsOutputToContain('no key change in progress')->assertFailed();
    }

    public function test_nothing_is_converted_before_the_site_uses_the_new_key(): void
    {
        $store = $this->storeWithSecrets();
        $this->step('start');

        $this->artisan('security:replace-app-key convert')->expectsOutputToContain('does not use the new key yet')->assertFailed();
        $this->artisan('security:replace-app-key finish')->assertFailed();
        $this->assertStringContainsString($this->oldKey, $this->env());
        $this->assertSecretsRead($store);
    }

    public function test_it_does_not_start_when_the_file_and_the_site_use_different_keys(): void
    {
        $this->saveEnv(str_replace($this->oldKey, $this->newKey(), $this->env()));
        $before = $this->env();

        $this->artisan('security:replace-app-key start')->expectsOutputToContain('not the one the site is using')->assertFailed();
        $this->assertSame($before, $this->env());

        $this->saveEnv("APP_NAME=Vynerix\n");
        $this->artisan('security:replace-app-key start')->assertFailed();
    }

    public function test_it_does_not_start_when_an_encrypted_value_is_in_an_unknown_place(): void
    {
        $store = $this->storeWithSecrets();
        DB::table('stores')->where('id', $store->id)->update(['address' => Crypt::encryptString('hidden')]);
        $before = $this->env();

        $this->artisan('security:replace-app-key check')->expectsOutputToContain('stores.address')->assertFailed();
        $this->artisan('security:replace-app-key start')->expectsOutputToContain('stores.address')->assertFailed();
        $this->assertSame($before, $this->env());
    }

    public function test_a_value_that_no_key_can_read_is_named_and_left_alone(): void
    {
        $store = $this->storeWithSecrets();
        $broken = $this->encrypter($this->newKey())->encryptString('lost long ago');
        DB::table('stores')->where('id', $store->id)->update(['gst_access_key' => $broken]);

        $this->artisan('security:replace-app-key check')->expectsOutputToContain("stores {$store->id} gst_access_key")->assertSuccessful();
        $this->replaceKey();

        $this->assertSame($broken, DB::table('stores')->where('id', $store->id)->value('gst_access_key'));
        $this->assertSame('einvoice secret', $store->fresh()->einvoice_password);
    }

    public function test_no_step_prints_a_key_or_a_password(): void
    {
        $this->storeWithSecrets();
        $printed = '';
        foreach (['check', 'start', 'convert', 'finish', 'check'] as $step) {
            $this->withoutMockingConsoleOutput()->artisan('security:replace-app-key', ['step' => $step]);
            $printed .= $this->app[Kernel::class]->output();
            $this->rebuildConfig();
        }

        $this->assertStringContainsString('6 saved values use the current key', $printed);
        foreach ([$this->oldKey, (string) config('app.key'), 'secret', 'kept as it is'] as $private) {
            $this->assertStringNotContainsString($private, $printed);
        }
    }

    private function replaceKey(): void
    {
        $this->step('start');
        $this->rebuildConfig();
        $this->step('convert');
        $this->step('finish');
        $this->rebuildConfig();
    }

    private function step(string $step): void
    {
        $this->artisan('security:replace-app-key', ['step' => $step])->assertSuccessful()->run();
    }

    /** What "php artisan config:cache" does for the next request. */
    private function rebuildConfig(): void
    {
        $values = Dotenv::parse($this->env());
        config(['app.key' => $values['APP_KEY'], 'app.previous_keys' => array_values(array_filter(explode(',', $values['APP_PREVIOUS_KEYS'] ?? '')))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    private function storeWithSecrets(): Store
    {
        $store = Store::create(['name' => 'Main Store', 'code' => 'STR-KEY', 'is_active' => true, 'einvoice_password' => 'einvoice secret', 'gst_access_key' => 'gst secret',
            'backup_settings' => ['schedule_frequency' => 'daily', 'encryption_password_encrypted' => Crypt::encryptString('backup secret')]]);
        app(MessagingSettings::class)->save($store->id, 'sms', ['enabled' => true, 'auth_key' => 'sms secret']);
        SystemConfiguration::withoutGlobalScopes()->create(['store_id' => $store->id, 'group' => 'invoice_ai', 'key' => 'gemini_api_key', 'config_key' => 'gemini_api_key',
            'group_name' => 'invoice_ai', 'value' => Crypt::encryptString('ai secret'), 'config_value' => 'encrypted']);
        Storage::disk('local')->put('config-backups/before.json.enc', Crypt::encryptString('snapshot secret'));

        return $store;
    }

    private function assertSecretsRead(Store $store): void
    {
        $fresh = $store->fresh();
        $this->assertSame('einvoice secret', $fresh->einvoice_password);
        $this->assertSame('gst secret', $fresh->gst_access_key);
        $this->assertSame('backup secret', Crypt::decryptString($fresh->backup_settings['encryption_password_encrypted']));
        $this->assertSame('sms secret', app(MessagingSettings::class)->channel($store->id, 'sms')['secrets']['auth_key']);
        $this->assertSame('ai secret', Crypt::decryptString(DB::table('system_configurations')->where('key', 'gemini_api_key')->value('value')));
        $this->assertSame('snapshot secret', Crypt::decryptString(Storage::disk('local')->get('config-backups/before.json.enc')));
    }

    private function env(): string
    {
        return File::get($this->folder.'/.env');
    }

    private function saveEnv(string $text): void
    {
        File::put($this->folder.'/.env', $text);
    }

    private function newKey(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }

    private function encrypter(string $key): Encrypter
    {
        return new Encrypter((string) base64_decode(substr($key, 7)), 'AES-256-CBC');
    }
}
