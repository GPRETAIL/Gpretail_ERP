<?php

use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

require __DIR__.'/../tenant/bootstrap.php';

// A release puts the shared application into maintenance mode: this company waits with it.
if (file_exists($maintenance = APP_DIR.'/storage/framework/maintenance.php')) {
    require $maintenance;
}
if (file_exists($maintenance = TENANT_DIR.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

tenant_boot()->handleRequest(Request::capture());
