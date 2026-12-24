<?php

namespace App\Http\Controllers\Api\V1\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\UpdateNotificationPreferencesRequest;
use App\Services\Platform\PlatformPushClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationPreferenceController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => DB::table('notification_preferences')->where('user_id', $request->user()->id)->first(['marketing', 'push_enabled', 'quiet_start', 'quiet_end', 'timezone']) ?? ['marketing' => false, 'push_enabled' => false, 'quiet_start' => 21, 'quiet_end' => 8]]);
    }

    public function update(UpdateNotificationPreferencesRequest $request): JsonResponse
    {
        $data = $request->validated();
        DB::table('notification_preferences')->updateOrInsert(['user_id' => $request->user()->id], $data);
        app(PlatformPushClient::class)->request('contacts', ['contacts' => [app(PlatformPushClient::class)->contact($request->user())]]);

        return $this->show($request);
    }
}
