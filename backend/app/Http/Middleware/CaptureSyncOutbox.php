<?php

namespace App\Http\Middleware;

use App\Models\StoreLocalNode;
use App\Models\SyncOutboxEvent;
use App\Services\Platform\SyncApprovals;
use App\Services\Platform\SyncIds;
use App\Services\Platform\SyncSecrets;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Queues a copy of every successful mutating API write into sync_outbox, so
 * SyncCycleService can later push it to the other side (local -> cloud, or
 * cloud -> local when cloud accepted a direct write during a store's failover
 * window). See DocumentNumberService::resolve() for how a document number
 * minted on the original request survives being replayed later without
 * re-minting and colliding with itself.
 */
class CaptureSyncOutbox
{
    /**
     * Writes that are never replayed on the other server: this server's own sign-ins, keys, sync and backups.
     * Imports (/bulk, /import) are synced: DocumentNumberService keeps every number a request mints (a list per
     * prefix), SyncIds keeps every record number, and codes come from record numbers (NumbersCodeFromId).
     */
    private const EXCLUDED_PATH_FRAGMENTS = [
        'auth/',
        'realtime/', // Socket subscription signatures belong to this browser/node, not replicated business data.
        'remote-support/',
        // Reading an uploaded invoice with an outside AI service: nothing to replay, and it must not run twice. The
        // reviewed purchase (invoice-ai/process-flow) is ordinary data and is synced like any other write.
        'invoice-ai/extract',
        'invoice-ai/engine-config', // This server's own AI service keys.
        'phone-upload', // Upload from phone: a file handed to this server's page, for a few minutes.
        'sync/',
        'local-server-config',
        'backups', // Node-local archives/restore IDs and OCI/password fields must never be replayed.
        'login-sessions', // Sign-ins belong to each server: ending one on-prem must never touch a cloud token.
        'notifications/', // Each server's bell is its own (alerts, read marks, push devices).
        'connector/',
    ];

    /** Never replayed either: they send a message, which must go out once. A bill paid with points carries the customer's OTP approval (SyncApprovals). */
    private const SENDS_MESSAGE = ['/loyalty-redeem/*', '/messaging-settings/*/test', '/report-schedules/*/send-now'];

    /** A write that belongs to one server and is never replayed on the other (also applied to writes queued before it was excluded). */
    public static function neverSynced(string $path): bool
    {
        foreach (self::EXCLUDED_PATH_FRAGMENTS as $fragment) {
            if (str_contains($path, $fragment)) {
                return true;
            }
        }

        return self::sendsMessage($path);
    }

    public static function sendsMessage(string $path): bool
    {
        return Str::is(self::SENDS_MESSAGE, $path);
    }

    /** Whether the store works on two servers (on-premises and cloud). Without a store: whether any store here does. */
    public static function storeSyncs(?int $storeId = null): bool
    {
        return match (config('sync.node_role')) {
            'local' => true,
            'cloud' => StoreLocalNode::where('enabled', true)->when($storeId, fn ($q) => $q->where('store_id', $storeId))->exists(),
            default => false,
        };
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            app(SyncIds::class)->startRecording(); // The ids this write generates, for the other side to reuse.
        }
        $response = $next($request);

        $this->maybeCapture($request, $response);

        return $response;
    }

    private function maybeCapture(Request $request, Response $response): void
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return;
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return;
        }

        // A request already being replayed must never be re-queued -- that would
        // loop the same write back and forth between local and cloud forever.
        // Only a replay that proved its node keys: the header alone would let anyone keep a write from the other server.
        if ($request->attributes->get('authenticated_sync_replay') || $response->headers->get('X-Pos-Checkout-Replayed') === '1') {
            return;
        }

        $path = '/'.ltrim(preg_replace('#^api/#', '', $request->path()), '/');
        if (self::neverSynced($path)) {
            return;
        }

        $storeId = (int) $request->attributes->get('store_context_id');
        if ($storeId < 1) {
            return;
        }
        if (! self::storeSyncs($storeId)) {
            return;
        }

        $payload = SyncSecrets::forQueue($path, $request->except(['_syncIds', SyncApprovals::FIELD]), $request->user()?->approval_pin_hash);
        if ($ids = app(SyncIds::class)->recorded()) {
            $payload['_syncIds'] = $ids;
        }

        $mintedNumbers = $request->attributes->get('_mintedDocumentNumbers', []);
        if ($mintedNumbers) {
            $payload['_syncDocumentNumbers'] = $mintedNumbers;
        }

        SyncOutboxEvent::create([
            'store_id' => $storeId,
            'method' => $request->method(),
            'path' => $path,
            'payload' => $payload,
            'headers' => ['Content-Type' => $request->header('Content-Type', 'application/json')],
            'idempotency_key' => (string) Str::uuid7(), // Time-ordered: keeps the outbox index compact.
            // Who made it, so the replay on the other server is saved under the same person, not the sync user.
            'actor_username' => $request->user()?->role === 'sync_system' ? null : $request->user()?->username,
            'status' => 'pending',
        ]);
    }
}
