<?php

use App\Http\Middleware\AuthenticateSyncReplay;
use App\Http\Middleware\AuthorizeBusinessAction;
use App\Http\Middleware\CaptureSyncOutbox;
use App\Http\Middleware\MeasureApiPerformance;
use App\Http\Middleware\ResolveStoreContext;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// putenv()/getenv() are process-wide, not per-request, under Apache's
// threaded mpm_winnt + mod_php (and any other threaded/coroutine SAPI).
// phpdotenv's default PutenvAdapter uses them, so concurrent requests can
// race on that shared C-runtime environment table: one thread's read can
// intermittently miss a key another thread is mid-write on, and Laravel
// silently falls back to config defaults (APP_ENV=production,
// DB_CONNECTION=sqlite) instead of throwing - this was firing intermittently
// in production.ERROR/local.ERROR log entries. $_ENV/$_SERVER, which this
// disables in favor of, are true per-request PHP arrays and immune to this.
Env::disablePutenv();

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('api')->prefix('api')->group(base_path('routes/invoice_ai.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Must run before auth:sanctum so a validated node-trust replay can
        // supply an authenticated user before Sanctum looks for a token.
        // Group prepend alone doesn't guarantee this -- auth:sanctum is
        // applied as separate route-level middleware (routes/api.php), and
        // the framework's default priority list reorders regardless of group
        // registration order. That list references the *interface*
        // Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests (which
        // Authenticate implements), not the concrete class -- pin against
        // that, or this silently sorts to run after auth and never executes.
        $middleware->append(SecurityHeaders::class);
        $middleware->prependToGroup('api', [MeasureApiPerformance::class, AuthenticateSyncReplay::class]);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, AuthenticateSyncReplay::class);
        $middleware->prependToPriorityList(AuthenticateSyncReplay::class, MeasureApiPerformance::class);
        $middleware->appendToGroup('api', [CaptureSyncOutbox::class]);
        $middleware->appendToGroup('api', [ResolveStoreContext::class, AuthorizeBusinessAction::class]);
        $middleware->appendToPriorityList(AuthenticatesRequests::class, ResolveStoreContext::class);
        $middleware->appendToPriorityList(ResolveStoreContext::class, AuthorizeBusinessAction::class);

        // This is a pure JSON API + React SPA - there is no server-rendered
        // "login" web route to redirect to. Without this, Laravel's default
        // auth:sanctum failure handler tries route('login') for any request
        // that didn't send an Accept: application/json header (real
        // frontend traffic always does - only direct/manual API callers
        // hit this) and crashes with a 500 RouteNotFoundException instead
        // of a clean 401.
        Authenticate::redirectUsing(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A record someone else deleted, or an old link: Laravel's own text names the class and the number.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            return $request->is('api/*') && $e->getPrevious() instanceof ModelNotFoundException
                ? response()->json(['success' => false, 'message' => 'This record no longer exists. It may have been deleted. Refresh the list.'], 404)
                : null;
        });

        // A clean, reliable 409 instead of a raw-SQL-message 500 -- SyncCycleService
        // depends on this specific status to recognize "this write already landed"
        // when replaying a queued event, which must work the same in production
        // (APP_DEBUG=false hides the SQL error text a naive text-match would need).
        $exceptions->render(function (UniqueConstraintViolationException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => 'This record already exists.',
            ], 409);
        });

        // PDOException, not only QueryException: a connection that fails while it is being opened is not wrapped in one.
        $exceptions->render(function (PDOException $e, Request $request) {
            if (! $request->is('api/*') || ! in_array((int) ($e->errorInfo[1] ?? $e->getCode()), [2002, 2003, 2006, 2013, 1040, 1203, 1226], true)) {
                return null;
            }

            return response()->json(['success' => false, 'code' => 'DATABASE_TEMPORARILY_UNAVAILABLE',
                'message' => 'The database is temporarily unavailable. If you were saving a sale, check sales history or retry the unchanged checkout to confirm its status.'], 503)->header('Retry-After', '3');
        });
    })
    ->create();
