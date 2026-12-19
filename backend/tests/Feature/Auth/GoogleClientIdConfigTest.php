<?php

namespace Tests\Feature\Auth;

use Illuminate\Support\Env;
use Tests\TestCase;

class GoogleClientIdConfigTest extends TestCase
{
    private const SHARED = '738273407491-8lep5sg3cm09hvs3jmcv0f3e8boki2bf.apps.googleusercontent.com';

    private function clientIdFor(?string $value): string
    {
        $key = 'APP_GOOGLE_CLIENT_ID';
        $saved = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);
        if ($value !== null) {
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv($key.'='.$value);
        }
        Env::enablePutenv();
        try {
            return (require base_path('config/services.php'))['google']['client_id'];
        } finally {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
            if ($saved[0] !== null) {
                $_SERVER[$key] = $saved[0];
            }
            if ($saved[1] !== null) {
                $_ENV[$key] = $saved[1];
            }
            if ($saved[2] !== false) {
                putenv($key.'='.$saved[2]);
            }
        }
    }

    public function test_unset_or_empty_uses_the_shared_vynerix_client_id(): void
    {
        $this->assertSame(self::SHARED, $this->clientIdFor(null));
        $this->assertSame(self::SHARED, $this->clientIdFor(''));
        $this->assertSame(self::SHARED, $this->clientIdFor('   '));
    }

    public function test_a_company_client_id_overrides_the_shared_one(): void
    {
        $this->assertSame('own-company.apps.googleusercontent.com', $this->clientIdFor(' own-company.apps.googleusercontent.com '));
    }

    public function test_off_hides_google_sign_in(): void
    {
        $this->assertSame('', $this->clientIdFor('off'));
        $this->assertSame('', $this->clientIdFor('OFF'));
        $this->assertSame('', $this->clientIdFor('false'));
    }

    public function test_auth_config_reports_google_enabled_with_the_shared_id_by_default(): void
    {
        config(['services.google.client_id' => $this->clientIdFor(null)]);

        $this->getJson('/api/auth/config')->assertOk()
            ->assertJsonPath('data.google_enabled', true)
            ->assertJsonPath('data.google_client_id', self::SHARED);
    }
}
