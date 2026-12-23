<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\Settings\ApplicationSettings;
use App\Services\Settings\SettingHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Settings > Application Settings: every setting of the store on one page. Each one is changed on its own page. */
class ApplicationSettingsController extends Controller
{
    public function index(Request $request, ApplicationSettings $settings): JsonResponse
    {
        $store = Store::withoutGlobalScopes()->find($request->attributes->get('store_context_id'));
        abort_unless($store, 422, 'Select a store at the top to see its settings.');

        return response()->json(['success' => true, 'data' => ['values' => $settings->values($store), 'changes' => (object) SettingHistory::forStore((int) $store->id)]]);
    }
}
