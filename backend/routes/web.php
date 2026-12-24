<?php

use App\Http\Controllers\WebAppController;
use Illuminate\Support\Facades\Route;

Route::get('/robots.txt', [WebAppController::class, 'robots']);
Route::get('/sitemap.xml', [WebAppController::class, 'sitemap']);

// The React app's index.html for every other address.
Route::get('/{any?}', [WebAppController::class, 'page'])
    ->where('any', '^(?!api|storage/).*$'); // storage/ is Laravel's signed private-file route.
