<?php

namespace App\Services\Notifications;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** A bell message about something that failed on its own (nobody was at the screen), for the people who can put it right. */
class StoreAlerts
{
    /**
     * To the store's admins, and to $alsoUserId (who set the thing up).
     *
     * @param  array{type: string, title: string, message: string, link?: string, reference_type?: string, reference_id?: int}  $alert
     */
    public static function toAdmins(int $storeId, array $alert, ?int $alsoUserId = null): void
    {
        $company = DB::table('stores')->where('id', $storeId)->value('platform_company_code');
        $admins = User::query()->where('is_active', true)->whereIn('role', ['admin', 'super_admin'])
            ->where(fn ($q) => $q->where('store_id', $storeId)
                ->orWhereIn('id', DB::table('user_store_access')->where('store_id', $storeId)->select('user_id'))
                ->orWhere(fn ($q) => $q->whereNull('store_id')->where(fn ($q) => $q->whereNull('platform_company_code')->orWhere('platform_company_code', $company))))
            ->pluck('id');
        if ($alsoUserId && User::whereKey($alsoUserId)->where('is_active', true)->exists()) {
            $admins->push($alsoUserId);
        }
        foreach ($admins->map(fn ($id) => (int) $id)->unique() as $userId) {
            Notification::create([...$alert, 'title' => mb_substr($alert['title'], 0, 250), 'message' => mb_substr($alert['message'], 0, 1000), 'store_id' => $storeId, 'user_id' => $userId]);
        }
    }
}
