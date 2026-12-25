<?php

namespace App\Models;

use App\Casts\EncryptedJson;
use App\Services\Platform\SyncApprovals;
use App\Services\Platform\SyncSecrets;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncOutboxEvent extends Model
{
    use HasFactory;

    protected $table = 'sync_outbox';

    protected $fillable = [
        'store_id',
        'method',
        'path',
        'payload',
        'headers',
        'idempotency_key',
        'status',
        'attempts',
        'last_error',
        'synced_at',
        'actor_username',
    ];

    /** What was typed, passwords and keys included: only the other server gets it (forReplay). */
    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'payload' => EncryptedJson::class,
            'headers' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    /** The payload as it is sent to the other server: with who approved it, when it needed an approval. */
    public function forReplay(): array
    {
        return SyncApprovals::attach(SyncSecrets::forSending((string) $this->path, $this->payload ?? []));
    }

    /** The other server has it: only what was changed is kept, without passwords, PINs and keys. */
    public function markSent(?string $note = null): void
    {
        $this->fill(['status' => 'acked', 'synced_at' => now(), 'last_error' => $note]);
        try {
            $payload = $this->payload;
            if ($payload && ($kept = SyncSecrets::strip($payload)) !== $payload) {
                $this->payload = $kept;
            }
        } catch (DecryptException) {
            $this->payload = null;
        }
        $this->save();
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
