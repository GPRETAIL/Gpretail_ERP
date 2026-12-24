<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * The web app's page, and the two files that tell search engines and AI tools about this site. They come from here and
 * not from public/ because each company's site has its own address on the same files (public/.htaccess sends them here).
 */
class WebAppController extends Controller
{
    /**
     * The first part of every address the web app has (frontend/src/app); HomeRouteTest compares the two. Any other
     * address still opens the app, but answers 404, so nothing takes it for a page that exists.
     */
    public const PAGES = [
        'activate', 'analytical', 'app', 'crm', 'dashboard', 'finance', 'hr', 'hrms', 'login', 'masters', 'modules',
        'notifications', 'phone-upload', 'profile', 'remote-support', 'sales', 'set-password', 'settings', 'store',
        'store-activation', 'user-access', 'warehouse',
    ];

    /** Answers that must never be served from an old saved copy, by a browser or by the hosting's cache. */
    private const ALWAYS_FRESH = ['Cache-Control' => 'no-cache'];

    public function page(Request $request, string $any = ''): BaseResponse
    {
        // A file that is not there is "not found", never the app's page: browsers and crawlers would take that for the file.
        abort_if(preg_match('#(^|/)\.well-known/|\.(txt|xml|json|js|mjs|css|map|png|jpe?g|gif|svg|ico|webp|woff2?|webmanifest|pdf|zip)$#i', $any) === 1, 404);

        $file = public_path('index.html');
        if (! is_file($file)) {
            return response()->json(['status' => 'healthy', 'service' => 'Vynerix API']);
        }

        $first = in_array($any, ['', 'index.html'], true);
        if ($first && str_contains((string) $request->header('Accept'), 'text/markdown') && is_file(public_path('llms.txt'))) {
            return response((string) file_get_contents(public_path('llms.txt')), 200, self::ALWAYS_FRESH + [
                'Content-Type' => 'text/markdown; charset=UTF-8', 'Vary' => 'Accept',
            ]);
        }

        $home = e(url('/').'/');
        $html = str_replace('</head>', '<link rel="canonical" href="'.$home.'" /></head>', (string) file_get_contents($file));
        $known = $first || in_array(strtolower(explode('/', $any)[0]), self::PAGES, true);

        $response = response($html, $known ? 200 : 404, self::ALWAYS_FRESH + [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => SecurityHeaders::APP_POLICY,
            'Link' => '<'.url('/').'/>; rel="canonical", </llms.txt>; rel="alternate"; type="text/plain"',
            'Vary' => 'Accept',
        ])->setEtag(sha1($html));
        if ($known) {
            $response->isNotModified($request); // An unchanged page is answered with a short 304.
        }

        return $response;
    }

    public function robots(): Response
    {
        $lines = [
            '# The sign-in page of a private business app. The product website is https://gpsoftware.in/',
            'User-agent: *',
            'Content-Signal: search=yes, ai-train=no',
            'Disallow:',
            '',
            'Sitemap: '.url('/sitemap.xml'),
        ];

        return response(implode("\n", $lines)."\n", 200, self::ALWAYS_FRESH + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** Only the first page is public; everything else needs a sign-in. */
    public function sitemap(): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'.e(url('/').'/').'</loc></url></urlset>'."\n";

        return response($xml, 200, self::ALWAYS_FRESH + ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
