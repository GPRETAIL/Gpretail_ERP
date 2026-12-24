<?php

namespace App\Services\Platform;

use App\Models\PlatformActivation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Tenancy\MobileAccess;
use App\Services\Tenancy\StoreContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PlatformPushClient
{
    /** The id Vynerix Admin knows this user's devices by. It must stay the same, or their notifications stop. */
    public function userKey(User $user, ?object $preferences = null): string
    {
        $preferences ??= DB::table('notification_preferences')->where('user_id', $user->id)->first();

        return $preferences?->push_key ?: hash_hmac('sha256', PlatformActivation::current()?->deployment_id.'|'.$user->id, (string) config('app.key'));
    }

    /** Before the app key is replaced: saves the ids made with it for everyone who has a device registered. */
    public function keepUserKeys(): void
    {
        User::withoutGlobalScopes()->whereIn('id', DB::table('notification_devices')->select('user_id'))->orderBy('id')
            ->each(fn (User $user) => DB::table('notification_preferences')->updateOrInsert(['user_id' => $user->id], ['push_key' => $this->userKey($user)]));
    }

    /** Set when Vynerix Admin did not answer: the rest of this run's pushes are skipped, the next run tries again. */
    private bool $unreachable = false;

    public function request(string $path, array $data = [], string $method = 'POST'): array
    {
        $activation = PlatformActivation::current();
        $url = rtrim((string) config('platform.base_url'), '/');
        if (! $activation?->activated || ! $activation->sync_token || ! str_starts_with($url, 'https://') || $this->unreachable) {
            return ['ok' => false, 'data' => []];
        }
        try {
            $client = Http::timeout(10)->withoutRedirecting()->withToken($activation->sync_token);
            $response = $client->send($method, $url.'/api/v1/tenant/'.$activation->company_code.'/push/'.$path, $method === 'GET' ? [] : ['json' => array_merge(['deployment_id' => $activation->deployment_id], $data)]);

            return ['ok' => $response->successful() && (bool) $response->json('success'), 'data' => $response->json('data') ?? []];
        } catch (ConnectionException $error) {
            // Vynerix Admin slow or briefly unreachable: this runs every minute and tries again by itself, so it is a
            // warning, not an error alert. Further calls in this run would only wait out another timeout each.
            $this->unreachable = true;
            Log::warning('GP Admin push: '.$error->getMessage());

            return ['ok' => false, 'data' => []];
        } catch (\Throwable $error) {
            report($error);

            return ['ok' => false, 'data' => []];
        }
    }

    public function contact(User $user): array
    {
        $stores = app(StoreContext::class)->stores($user);
        $preferences = DB::table('notification_preferences')->where('user_id', $user->id)->first();

        return ['user_key' => $this->userKey($user, $preferences), 'email_hash' => hash('sha256', strtolower(trim($user->email))),
            'active' => (bool) $user->is_active && ((bool) $user->web_access || (bool) $user->mobile_access || app(MobileAccess::class)->tenantAdmin($user)),
            'tenant_admin' => app(MobileAccess::class)->tenantAdmin($user), 'store_admin' => in_array($user->role, ['admin', 'super_admin'], true),
            'marketing' => (bool) ($preferences->marketing ?? false), 'quiet_start' => $preferences->quiet_start ?? 21, 'quiet_end' => $preferences->quiet_end ?? 8, 'timezone' => $preferences->timezone ?? config('app.timezone'),
            'store_ids' => $stores->pluck('platform_store_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
            'warehouse_ids' => Warehouse::withoutGlobalScopes()->where('platform_company_code', $user->platform_company_code)->whereIn('store_id', $stores->pluck('id'))->pluck('platform_warehouse_id')->filter()->map(fn ($id) => (int) $id)->values()->all()];
    }

    public function syncContacts(): void
    {
        $activation = PlatformActivation::current();
        if (! $activation?->activated) {
            return;
        }
        User::where('platform_company_code', $activation->company_code)->orderBy('id')->chunkById(100, function ($users) {
            $this->request('contacts', ['contacts' => $users->map(fn ($user) => $this->contact($user))->all()]);
        });
        $reads = DB::table('notification_receipts as receipt')->join('app_notifications as message', 'message.id', '=', 'receipt.notification_id')->join('users', 'users.id', '=', 'receipt.user_id')->where('message.platform_company_code', $activation->company_code)->whereNotNull('message.platform_message_uuid')->whereNull('receipt.reported_at')->select('receipt.id', 'receipt.user_id', 'message.platform_message_uuid')->limit(100)->get();
        if ($reads->isNotEmpty()) {
            $payload = $reads->map(fn ($row) => ['uuid' => $row->platform_message_uuid, 'user_key' => $this->userKey(User::findOrFail($row->user_id))])->all();
            if ($this->request('read', ['reads' => $payload])['ok']) {
                DB::table('notification_receipts')->whereIn('id', $reads->pluck('id'))->update(['reported_at' => now()]);
            }
        }
        DB::table('notification_devices')->orderBy('id')->chunkById(100, function ($devices) {
            foreach ($devices as $device) {
                $user = User::find($device->user_id);
                $token = DB::table('personal_access_tokens')->where('id', $device->token_id)->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
                if (! $user || ! $token || ! $user->is_active) {
                    if ($user && $this->request('unsubscribe', ['user_key' => $this->userKey($user), 'device_id' => $device->device_id])['ok']) {
                        DB::table('notification_devices')->where('id', $device->id)->delete();
                    }
                }
            }
        });
    }
}
