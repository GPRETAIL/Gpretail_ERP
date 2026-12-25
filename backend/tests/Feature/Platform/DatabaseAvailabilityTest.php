<?php

namespace Tests\Feature\Platform;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PDOException;
use Tests\TestCase;

class DatabaseAvailabilityTest extends TestCase
{
    public function test_connection_failures_are_temporary_and_do_not_disclose_database_or_token_details(): void
    {
        config(['app.debug' => true]);
        Route::get('/api/test-database-unavailable', function () {
            $error = new PDOException('Operation not permitted: private database and token');
            $error->errorInfo = ['HY000', 2002, 'Operation not permitted'];
            throw new QueryException('mysql', 'select secret from private_tokens', [], $error);
        });
        $response = $this->getJson('/api/test-database-unavailable')->assertStatus(503)->assertHeader('Retry-After', '3')->assertJsonPath('code', 'DATABASE_TEMPORARILY_UNAVAILABLE');
        $this->assertStringNotContainsString('private_tokens', $response->getContent());
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
    }

    public function test_a_connection_that_cannot_be_opened_is_temporary_too(): void
    {
        Route::get('/api/test-database-closed', fn () => throw new PDOException('SQLSTATE[HY000] [2002] refused', 2002));
        $this->getJson('/api/test-database-closed')->assertStatus(503)->assertJsonPath('code', 'DATABASE_TEMPORARILY_UNAVAILABLE');

        Route::get('/api/test-database-fault', fn () => throw new PDOException('something else', 7));
        $this->getJson('/api/test-database-fault')->assertStatus(500);
    }

    public function test_the_health_address_says_so_when_the_database_is_away(): void
    {
        $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'UP');
        DB::shouldReceive('select')->andThrow(new PDOException('SQLSTATE[HY000] [2002] refused', 2002));
        $this->getJson('/api/health')->assertStatus(503)->assertExactJson(['status' => 'DOWN', 'database' => 'DOWN']);
    }
}
