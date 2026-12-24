<?php

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;

// Serve React SPA index.html for all frontend web routes
Route::get('/{any?}', function (string $any = '') {
    // A file that is not there is "not found", never the app's page: browsers and crawlers would take that for the file.
    abort_if(preg_match('#(^|/)\.well-known/|\.(txt|xml|json|js|mjs|css|map|png|jpe?g|gif|svg|ico|webp|woff2?|webmanifest|pdf|zip)$#i', $any) === 1, 404);
    $indexPath = public_path('index.html');
    if (file_exists($indexPath)) {
        return response()->file($indexPath, [
            'Content-Security-Policy' => SecurityHeaders::APP_POLICY,
            'Link' => '<'.url('/').'/>; rel="canonical", </llms.txt>; rel="alternate"; type="text/plain"',
        ]);
    }

    return response()->json([
        'status' => 'healthy',
        'service' => 'Next ERP SaaS API',
        'version' => '13.26.1',
        'php' => PHP_VERSION,
    ]);
})->where('any', '^(?!api|storage/).*$'); // storage/ is Laravel's signed private-file route.
