<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Code under test (the store server copy) sets a time limit, which would then stop the rest of the suite.
        set_time_limit(0);

        // Tests run on SQLite, which has the REGEXP operator but no function behind it; MySQL in production has both.
        $pdo = DB::connection()->getDriverName() === 'sqlite' ? DB::connection()->getPdo() : null;
        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('regexp', fn ($pattern, $value) => (int) preg_match('/'.str_replace('/', '\/', (string) $pattern).'/u', (string) $value), 2);
        }
    }
}
