<?php

namespace App\Http\Controllers\Api\V1\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\RealtimeAuthRequest;
use App\Services\Notifications\RealtimeService;
use Illuminate\Http\JsonResponse;

class RealtimeController extends Controller
{
    /** Signs a private-channel subscription for the browser's Pusher/Reverb connection. */
    public function auth(RealtimeAuthRequest $request, RealtimeService $realtime): JsonResponse
    {
        $data = $request->validated();
        if (isset($data['channel_names'])) {
            // A channel this user may not join is null; the others still work.
            $channels = [];
            foreach (array_unique($data['channel_names']) as $channel) {
                $signed = $realtime->authorize($request->user(), $channel, $data['socket_id']);
                $channels[$channel] = $signed ? json_decode($signed, true) : null;
            }

            return response()->json(['channels' => $channels]);
        }
        $signed = $realtime->authorize($request->user(), $data['channel_name'], $data['socket_id']);
        abort_unless($signed, 403, 'You cannot listen to this channel.');

        return response()->json(json_decode($signed, true));
    }
}
