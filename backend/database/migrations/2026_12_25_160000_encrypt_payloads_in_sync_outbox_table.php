<?php

use App\Casts\EncryptedJson;
use App\Services\Platform\SyncSecrets;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Writes queued for a store's other server were kept as plain text, passwords, PINs and message keys included.
 * Writes already sent lose those values; the ones still waiting keep only what the other server needs. All are encrypted
 * (the app reads both forms). Safe to run again: a row already done is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $pins = DB::table('users')->whereNotNull('approval_pin_hash')->whereNotNull('username')->pluck('approval_pin_hash', 'username');
        $this->rewrite(function (object $row) use ($pins) {
            $payload = json_decode((string) $row->payload, true);
            if (! is_array($payload)) {
                return null; // Encrypted already.
            }
            $payload = $row->status === 'acked' ? SyncSecrets::strip($payload)
                : SyncSecrets::forQueue((string) $row->path, $payload, $pins[(string) $row->actor_username] ?? null);

            return EncryptedJson::encrypt((string) json_encode($payload));
        });
    }

    /** Readable again for the code before this. What was taken out does not come back. */
    public function down(): void
    {
        $this->rewrite(function (object $row) {
            $text = json_decode((string) $row->payload, true);
            try {
                return is_string($text) ? Crypt::decryptString($text) : null;
            } catch (DecryptException) {
                return null;
            }
        });
    }

    /** @param Closure(object): ?string $change the new payload, or null to leave the row alone */
    private function rewrite(Closure $change): void
    {
        DB::table('sync_outbox')->whereNotNull('payload')->select(['id', 'path', 'status', 'actor_username', 'payload'])->chunkById(200, function ($rows) use ($change) {
            DB::transaction(function () use ($rows, $change) {
                foreach ($rows as $row) {
                    if (($new = $change($row)) !== null) {
                        DB::table('sync_outbox')->where('id', $row->id)->update(['payload' => $new]);
                    }
                }
            });
        });
    }
};
