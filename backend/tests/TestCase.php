<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests run on SQLite, which has the REGEXP operator but no function behind it; MySQL in production has both.
        $pdo = DB::connection()->getDriverName() === 'sqlite' ? DB::connection()->getPdo() : null;
        if ($pdo && method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('regexp', fn ($pattern, $value) => (int) preg_match('/'.str_replace('/', '\/', (string) $pattern).'/u', (string) $value), 2);
        }
    }
}
