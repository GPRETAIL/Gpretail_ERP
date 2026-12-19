<?php

/**
 * One company with its own database, running on the shared application files (see docs/deployment.md,
 * "Another company on the same files"). The shared code is read from the main application folder. The tenant
 * folder next to this file holds only what belongs to this company: .env (database login, app key), storage/
 * (logs, sessions, cache, uploads) and its own config cache.
 */
const TENANT_DIR = __DIR__;
define('APP_DIR', dirname(__DIR__, 2).'/dev.gpsoftware.in/public_html');

// Never start without this company's own settings. The shared folder's .env belongs to another company.
if (! is_file(TENANT_DIR.'/.env') || ! is_file(APP_DIR.'/artisan')) {
    http_response_code(503);
    header('Content-Type: text/plain');
    exit("This site is not configured. Contact support.\n");
}

// Must be in place before Laravel boots. The shared folder's bootstrap/cache/config.php is a copy of ANOTHER company's
// settings, so this company gets its own config cache path (the file does not exist until `config:cache` makes it).
foreach (['APP_CONFIG_CACHE' => TENANT_DIR.'/storage/config-cache.php'] as $key => $value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
    putenv("$key=$value");
}

function tenant_boot(): Illuminate\Foundation\Application
{
    require APP_DIR.'/vendor/autoload.php';
    $app = require_once APP_DIR.'/bootstrap/app.php';
    $app->useEnvironmentPath(TENANT_DIR);
    $app->useStoragePath(TENANT_DIR.'/storage');

    return $app;
}
