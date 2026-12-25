<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformActivation;
use App\Models\Store;
use App\Models\StoreLocalNode;
use App\Models\SyncOutboxEvent;
use App\Services\Backup\BackupService;
use App\Services\Platform\CounterClient;
use App\Services\Platform\FailoverIdentity;
use App\Services\Platform\LocalNodeRegistration;
use App\Services\Platform\PlatformClient;
use App\Services\Platform\RegisteredServerProbe;
use App\Services\Platform\SyncCycleService;
use App\Services\Platform\SyncIds;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;

class SyncController extends Controller
{
    /**
     * Called by the frontend's runtimeRouting.js (relative /api/connector/web-config, no
     * origin) to ask "is the server currently answering this request the store's local
     * install?" A local install has exactly one enabled store_local_nodes row (itself);
     * the cloud install never answers enabled here, since cloud never represents "a store's
     * local server."
     */
    public function webConfig(Request $request)
    {
        if (config('sync.node_role') !== 'local') {
            return response()->json(['success' => true, 'data' => ['enabled' => false]]);
        }

        $node = StoreLocalNode::where('enabled', true)->first();

        if (! $node) {
            return response()->json(['success' => true, 'data' => ['enabled' => false]]);
        }

        // Counters waiting on the cloud after an outage come back only once both sides are caught up.
        $handshake = app(LocalNodeRegistration::class)->handshakeState($node);

        return response()->json([
            'success' => true,
            'data' => [
                'enabled' => true,
                'tenant_key' => $node->tenant_key,
                'cloud_api_base_url' => LocalNodeRegistration::cloudApiBase($node->cloud_server_url),
                'local_healthy' => true,
                ...$handshake,
            ],
        ]);
    }

    /**
     * Cloud. An on-prem server connects to this store with a cloud company admin's sign-in and gets its sync
     * identity. The password is checked like a sign-in (lockout included) and never stored.
     */
    public function registerNode(Request $request, FailoverIdentity $identity)
    {
        abort_if(config('sync.node_role') === 'local', 409, 'This is an on-prem server, not the cloud.');
        $data = $request->validate([
            'username' => 'required|string|max:255',
            'password' => 'required|string|max:255',
            'platform_store_id' => 'nullable|max:100', // A number on some installs, text on others.
            'store_code' => 'nullable|string|max:100',
            'counter_url' => 'nullable|url:http,https|max:2048',
        ]);
        $result = $identity->registerNode($data['username'], $data['password'], isset($data['platform_store_id']) ? (string) $data['platform_store_id'] : null,
            $data['store_code'] ?? null, $data['counter_url'] ?? null, (string) $request->ip());

        return response()->json(['success' => true, 'message' => 'On-prem server connected.', 'data' => $result]);
    }

    /** Cloud. The store's users, for the on-prem server to copy (the cloud is the master for staff accounts). */
    /** Public: the version of the web app this server shares with its counter clients. */
    public function counterAppVersion(CounterClient $client)
    {
        $version = $client->version();

        return response()->json(['success' => $version !== null, 'data' => ['version' => $version]], $version ? 200 : 404);
    }

    /** Public: the web app (a zip of the build) for counter clients; it is the same code every browser loads. */
    public function counterAppBundle(CounterClient $client)
    {
        try {
            return response()->download($client->bundle(), 'vynerix-app.zip', ['Content-Type' => 'application/zip']);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 404);
        }
    }

    public function users(Request $request, FailoverIdentity $identity)
    {
        $node = $this->authenticateNode($request);
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant key or sync token'], 401);
        }

        return response()->json(['success' => true, 'data' => ['users' => $identity->storeUsers($node)]]);
    }

    /** Cloud. A sign-in for this store's cashier, used by the counters only while the on-prem server is down. */
    public function failoverSession(Request $request, FailoverIdentity $identity)
    {
        $node = $this->authenticateNode($request);
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant key or sync token'], 401);
        }
        $request->validate(['username' => 'required|string|max:255']);

        return response()->json(['success' => true, 'data' => $identity->issueFailoverToken($node, (string) $request->input('username'))]);
    }

    /** Cloud. Who a cloud sign-in belongs to, so the on-prem server can give that person an on-prem sign-in. */
    public function sessionUser(Request $request, FailoverIdentity $identity)
    {
        $node = $this->authenticateNode($request);
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant key or sync token'], 401);
        }
        $request->validate(['token' => 'required|string|max:500']);
        $username = $identity->sessionUsername($node, (string) $request->input('token'));

        return $username
            ? response()->json(['success' => true, 'data' => ['username' => $username]])
            : response()->json(['success' => false, 'message' => 'This cloud sign-in is not valid for this store.'], 401);
    }

    /**
     * Cloud. Remote Support for an on-prem server: it holds no platform token (that stays on the cloud), so it sends
     * its requests here and the cloud forwards them to Vynerix Support. The store is always the node's own.
     */
    public function remoteSupport(Request $request, PlatformClient $client, string $operation)
    {
        $node = $this->authenticateNode($request);
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant key or sync token'], 401);
        }
        $activation = PlatformActivation::current();
        if (! $activation?->activated) {
            return response()->json(['success' => false, 'message' => 'The cloud deployment is not activated.'], 503);
        }
        $payload = array_merge($request->except(['store_code', 'deployment_id']),
            $operation === 'request' ? ['store_code' => Store::whereKey($node->store_id)->value('code')] : []);
        $result = $client->remoteSupport($activation, $operation, $payload);

        return response()->json(['success' => $result['ok'], 'data' => $result['data'] ?? [], 'message' => $result['message'] ?? null],
            $result['ok'] ? 200 : ((int) $result['status'] ?: 503));
    }

    /** Cloud. How many cloud writes the on-prem server still has to apply. */
    public function outboundCount(Request $request)
    {
        $node = $this->authenticateNode($request);
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant key or sync token'], 401);
        }

        return response()->json(['success' => true, 'data' => ['pending' => SyncOutboxEvent::where('store_id', $node->store_id)->where('status', 'pending')->count()]]);
    }

    /**
     * Local -> cloud, called every sync:cycle. Just proves this store's local
     * install is alive and healthy; the cycle itself (not this endpoint) is what
     * actually pushes/pulls queued writes.
     */
    public function heartbeat(Request $request)
    {
        $node = $this->authenticateNode($request);
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant key or sync token'], 401);
        }

        $node->local_healthy = $request->boolean('local_healthy', true);
        $node->last_heartbeat_at = now();
        // The counters' address is set on the on-prem page and shown on the cloud's.
        if ($request->filled('counter_url') && filter_var($request->input('counter_url'), FILTER_VALIDATE_URL)
            && preg_match('#^https?://#i', (string) $request->input('counter_url'))) {
            $node->counter_url = mb_substr((string) $request->input('counter_url'), 0, 2048);
        }
        if ($request->filled('advertised_local_server_url')) {
            $normalizedUrl = app(RegisteredServerProbe::class)->normalize((string) $request->input('advertised_local_server_url'));
            $host = trim((string) parse_url($normalizedUrl, PHP_URL_HOST), '[]');
            abort_unless(
                filter_var($host, FILTER_VALIDATE_IP) && IpUtils::checkIp($host, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7']),
                422,
                'Advertised local server URL must be an approved private LAN IP.'
            );
            $node->advertised_local_server_url = $normalizedUrl;
        }
        $node->save();

        // The reply carries the current activation and store licence, so renewals reach the on-prem server by themselves.
        return response()->json(['success' => true, 'message' => 'Heartbeat recorded', 'data' => [
            'identity' => app(FailoverIdentity::class)->identityFor($node),
            'users_version' => hash('sha256', json_encode(app(FailoverIdentity::class)->storeUsers($node))),
        ]]);
    }

    /**
     * Cloud -> local. Returns this store's pending sync_outbox rows -- writes cloud
     * accepted directly while this store was failed over, waiting to be applied
     * locally once the local install is back and polling again.
     */
    public function outboundNext(Request $request)
    {
        $node = $this->authenticateNode($request);
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant key or sync token'], 401);
        }

        $limit = min(100, max(1, (int) $request->input('limit', 25)));

        $events = SyncOutboxEvent::where('store_id', $node->store_id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'method', 'path', 'payload', 'headers', 'actor_username'])
            ->map(function (SyncOutboxEvent $event) {
                try {
                    return [...$event->only(['id', 'method', 'path', 'headers', 'actor_username']), 'payload' => $event->forReplay()];
                } catch (DecryptException) {
                    // Queued before this server's key was changed: set aside, so it does not hold up the rest.
                    $event->update(['status' => 'failed', 'last_error' => 'This change cannot be read any more, because the key of this server was changed after it was made. Enter it again on the store server.']);

                    return null;
                }
            })->filter()->values();

        return response()->json([
            'success' => true,
            'data' => ['events' => $events],
        ]);
    }

    /**
     * Cloud -> local. Marks the given cloud-origin outbox rows as applied, so they
     * stop being returned by outboundNext().
     */
    public function outboundAck(Request $request)
    {
        $node = $this->authenticateNode($request);
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant key or sync token'], 401);
        }

        $ids = array_map('intval', (array) $request->input('event_ids', []));

        SyncOutboxEvent::where('store_id', $node->store_id)
            ->whereIn('id', $ids)
            ->get()->each(fn (SyncOutboxEvent $event) => $event->markSent());

        // Writes the on-prem server could not apply: after a few tries they are set aside as failed (shown under
        // Queued writes, with Retry), so they stop counting as "still to catch up".
        foreach (array_slice((array) $request->input('failed', []), 0, 100) as $failure) {
            $event = SyncOutboxEvent::where('store_id', $node->store_id)->where('status', 'pending')->find((int) ($failure['id'] ?? 0));
            if ($event) {
                $attempts = $event->attempts + 1;
                $event->update(['attempts' => $attempts, 'status' => $attempts >= 5 ? 'failed' : 'pending',
                    'last_error' => 'On-prem: '.mb_substr((string) ($failure['error'] ?? 'could not be applied'), 0, 500)]);
            }
        }

        return response()->json(['success' => true, 'message' => 'Acknowledged']);
    }

    /**
     * HTTP fallback trigger for sync:cycle, for local installs that do have inbound
     * access and prefer an external pinger over the local machine's own OS task
     * scheduler. Secret-token gated, mirrors BackupController::scheduledRun.
     */
    public function runCycle(Request $request)
    {
        // Header (or POST body) only: a token in the URL ends up in web server and proxy access logs.
        if ($request->query('token') !== null) {
            return response()->json(['success' => false, 'message' => 'Send the token in the X-Sync-Cron-Token header, not the URL.'], 400);
        }
        $token = (string) ($request->header('X-Sync-Cron-Token') ?? $request->post('token', ''));
        $secret = (string) config('sync.cron_secret');

        if (! $secret || ! hash_equals($secret, $token)) {
            return response()->json(['success' => false, 'message' => 'Invalid or missing sync cron token'], 403);
        }

        $result = app(SyncCycleService::class)->run();

        return response()->json(['success' => (bool) ($result['ran'] ?? false), 'data' => $result]);
    }

    /**
     * Cloud -> local. Full or incremental (?since=) snapshot of this store's data,
     * for a local install that's been offline long enough that per-event replay
     * (sync_outbox) isn't practical -- reinstall, long outage, or its own outbox
     * having been lost. Reuses the Backup Center's export engine (same scoping,
     * same table manifest); BackupService::mergeTablesFromExport() on the
     * receiving side is what makes applying this safe against a live database.
     */
    public function catchUpExport(Request $request)
    {
        $node = $this->authenticateNode($request);
        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant key or sync token'], 401);
        }

        $since = $request->filled('since') ? Carbon::parse($request->input('since')) : null;

        $backupService = app(BackupService::class);
        $exported = $backupService->exportTablesToJson($backupService->stripSensitiveTables($backupService->catchUpTableManifest()), $node->store_id, $since);

        return response()->json([
            'success' => true,
            'data' => [
                'exported_at' => now()->toIso8601String(),
                'tables' => $exported,
                // The on-prem server continues the store's document numbers from here, so a newly connected
                // server never re-issues a number the cloud already used (cloud failover bills use their own C series).
                'counters' => DB::table('document_number_counters')->where('store_id', $node->store_id)
                    ->where('origin', 'normal')->get(['prefix', 'period', 'origin', 'last_seq']),
                // The on-prem server starts its record numbers above every id used here (SyncIds).
                'id_floors' => app(SyncIds::class)->floors(),
            ],
        ]);
    }

    /**
     * Admin-facing: every store's local-server node and whether it looks stale
     * (enabled but hasn't heartbeated recently). Computed at read time from
     * last_heartbeat_at -- no background sweep/cron needed. Also folds in each
     * store's sync_outbox backlog (pending/failed counts) -- a node can heartbeat
     * fine while its own queued writes are stuck behind a failed one (pushPendingWrites
     * stops draining a batch on the first 5xx), which last_heartbeat_at alone can't
     * surface.
     */
    private function authorizedStoreIds(Request $request): array
    {
        return array_values(array_map('intval', (array) $request->attributes->get('store_context_ids', [])));
    }

    public function nodes(Request $request)
    {
        $staleThreshold = now()->subMinutes(5);
        $authorizedIds = $this->authorizedStoreIds($request);

        $outboxCounts = SyncOutboxEvent::selectRaw('store_id, status, COUNT(*) as total')
            ->whereIn('store_id', $authorizedIds)
            ->whereIn('status', ['pending', 'failed'])
            ->groupBy('store_id', 'status')
            ->get()
            ->groupBy('store_id');

        $nodes = StoreLocalNode::with('store:id,name,code')
            ->whereIn('store_id', $authorizedIds)
            ->orderBy('store_id')
            ->get()
            ->map(function (StoreLocalNode $node) use ($staleThreshold, $outboxCounts) {
                $counts = $outboxCounts->get($node->store_id, collect());
                $pending = (int) ($counts->firstWhere('status', 'pending')->total ?? 0);
                $failed = (int) ($counts->firstWhere('status', 'failed')->total ?? 0);

                return [
                    'store_id' => $node->store_id,
                    'store_name' => $node->store?->name,
                    'store_code' => $node->store?->code,
                    'enabled' => $node->enabled,
                    'local_healthy' => $node->local_healthy,
                    'last_heartbeat_at' => optional($node->last_heartbeat_at)->toIso8601String(),
                    'last_catch_up_at' => optional($node->last_catch_up_at)->toIso8601String(),
                    'is_stale' => $node->enabled && (! $node->last_heartbeat_at || $node->last_heartbeat_at->lt($staleThreshold)),
                    'outbox_pending' => $pending,
                    'outbox_failed' => $failed,
                ];
            });

        return response()->json(['success' => true, 'data' => ['nodes' => $nodes]]);
    }

    /**
     * Admin-facing drill-down behind the nodes() summary counts: the actual queued
     * writes for one store, newest first, optionally narrowed to one status. This is
     * what lets an admin see *why* a store's outbox is backed up (last_error) instead
     * of just that it is.
     */
    public function outboxEvents(Request $request)
    {
        $storeId = (int) ($request->input('store_id') ?: $this->resolveStoreId($request, 0));
        if (! $storeId) {
            return response()->json(['success' => false, 'message' => 'store_id is required'], 422);
        }

        $authorizedIds = $this->authorizedStoreIds($request);
        if (! in_array($storeId, $authorizedIds, true)) {
            return response()->json(['success' => false, 'code' => 'STORE_ACCESS_DENIED', 'message' => 'You are not assigned to this store.'], 403);
        }

        $query = SyncOutboxEvent::where('store_id', $storeId);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $events = $query->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'method', 'path', 'status', 'attempts', 'last_error', 'synced_at', 'created_at']);

        return response()->json(['success' => true, 'data' => ['events' => $events]]);
    }

    /**
     * Resets one failed event back to pending so the next sync:cycle run picks it up
     * again -- for a transient failure (cloud was briefly unhealthy) rather than a
     * genuine bad payload, which just needs one more attempt rather than a code fix.
     */
    public function retryOutboxEvent(Request $request, $id)
    {
        $authorizedIds = $this->authorizedStoreIds($request);
        $event = SyncOutboxEvent::whereIn('store_id', $authorizedIds)->find($id);
        if (! $event) {
            return response()->json(['success' => false, 'message' => 'Sync event not found'], 404);
        }

        $event->update(['status' => 'pending', 'attempts' => 0, 'last_error' => null]);

        return response()->json(['success' => true, 'data' => $event->only(['id', 'status'])]);
    }

    /**
     * Bulk version of retryOutboxEvent for one store -- clearing a whole backlog after
     * fixing whatever caused it (e.g. cloud was down for an hour) shouldn't need one
     * click per event.
     */
    public function retryAllFailed(Request $request)
    {
        $storeId = (int) ($request->input('store_id') ?: $this->resolveStoreId($request, 0));
        if (! $storeId) {
            return response()->json(['success' => false, 'message' => 'store_id is required'], 422);
        }

        $authorizedIds = $this->authorizedStoreIds($request);
        if (! in_array($storeId, $authorizedIds, true)) {
            return response()->json(['success' => false, 'code' => 'STORE_ACCESS_DENIED', 'message' => 'You are not assigned to this store.'], 403);
        }

        $count = SyncOutboxEvent::where('store_id', $storeId)
            ->where('status', 'failed')
            ->update(['status' => 'pending', 'attempts' => 0, 'last_error' => null]);

        return response()->json(['success' => true, 'data' => ['retried' => $count]]);
    }

    private function authenticateNode(Request $request): ?StoreLocalNode
    {
        $tenantKey = (string) $request->header('X-Tenant-Key', '');
        $syncToken = (string) $request->header('X-Sync-Token', '');

        if (! $tenantKey || ! $syncToken) {
            return null;
        }

        $node = StoreLocalNode::where('tenant_key', $tenantKey)->where('enabled', true)->first();

        if (! $node || ! hash_equals($node->sync_token, $syncToken)) {
            return null;
        }

        return $node;
    }
}
