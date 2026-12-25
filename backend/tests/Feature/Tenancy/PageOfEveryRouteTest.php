<?php

namespace Tests\Feature\Tenancy;

use App\Services\Tenancy\MobileAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every signed-in address belongs to a page of the menu, so the ticks in User Access decide who may use it. A
 * controller without a page is checked by role only: the ticks are saved but do nothing.
 */
class PageOfEveryRouteTest extends TestCase
{
    /** Controllers with no page on purpose. Add one here only with the reason why no tick can cover it. */
    private const NO_PAGE = [
        'ApprovalController' => 'Discount and refund approvals: the role and its approval limit decide; a cashier asks from any billing page.',
        'AuthController' => 'Your own sign-in, password and counter. The connection to the local server is for administrators only.',
        'ClientErrorController' => 'Error reports sent by the browser itself.',
        'LoginSessionController' => 'Checked in the controller: only the company administrator.',
        'MobileAccessController' => 'What the phone app may open for you.',
        'NotificationController' => 'Your own notifications.',
        'NotificationPreferenceController' => 'Your own notification choices.',
        'PushSubscriptionController' => 'Your own phone or browser.',
        'RealtimeController' => 'Live updates of what you may already read.',
        'RemoteSupportController' => 'Asking for support, open to everyone; the controller checks who asked.',
        'StaffAppController' => 'The staff app: only your own data and team.',
        'StaffAuthController' => 'The staff app: changing your own PIN.',
        'StaffCompanyController' => 'The staff app: notices and requests addressed to you.',
        'StoreActivationController' => 'Works before a store exists; the controller checks for the company administrator.',
        'SyncController' => 'Two-server copy: the role check lets administrators only.',
        'ThemeWorkspaceController' => 'Checked in the controller: who may change the look.',
    ];

    private function signedInRoutes(): array
    {
        return array_filter(iterator_to_array(Route::getRoutes()), fn ($route) => in_array('auth:sanctum', $route->gatherMiddleware(), true));
    }

    public function test_every_signed_in_route_has_a_page_or_a_reason(): void
    {
        $access = app(MobileAccess::class);
        $missing = $seen = [];
        foreach ($this->signedInRoutes() as $route) {
            $controller = class_basename($route->getControllerClass() ?? '');
            $request = Request::create('/'.preg_replace('/\{\w+\??\}/', '1', $route->uri()), $route->methods()[0]);
            $request->setRouteResolver(fn () => $route->bind($request));
            $pages = $access->pages($request);
            if ($pages === []) {
                $seen[$controller] = true;
                if (! isset(self::NO_PAGE[$controller])) {
                    $missing[] = $controller.'::'.$route->getActionMethod();
                }
            }
            foreach ($pages as $page) {
                $this->assertMatchesRegularExpression('#^/(dashboard|warehouse|crm|sales|finance|store|analytical|masters|hrms|settings)/[a-z0-9_/-]+$#', $page, $controller);
            }
        }

        $this->assertNotEmpty($seen);
        $this->assertSame([], array_values(array_unique($missing)), 'Add these controllers to MobileAccess (PAGES or ACTION_PAGES), so the ticks in User Access count for them.');
        $this->assertSame([], array_diff(array_keys(self::NO_PAGE), array_keys($seen)), 'These no longer need a place on the list of exceptions.');
    }

    /** A page that no menu entry and no preset knows would lock everybody out. */
    public function test_the_books_and_purchase_orders_name_pages_the_presets_know(): void
    {
        $presets = json_decode(file_get_contents(config_path('role_page_presets.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($this->signedInRoutes() as $route) {
            if (! in_array(class_basename($route->getControllerClass() ?? ''), ['AccountingController', 'OpeningBalanceController', 'GstReturnController', 'PurchaseOrderController', 'StockOutwardController'], true)) {
                continue;
            }
            $request = Request::create('/'.preg_replace('/\{\w+\??\}/', '1', $route->uri()), $route->methods()[0]);
            $request->setRouteResolver(fn () => $route->bind($request));
            foreach (app(MobileAccess::class)->pages($request) as $page) {
                $this->assertArrayHasKey($page, $presets['manager'], $route->uri());
            }
        }
    }
}
