<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file added to a transport entry, kept out of the public folder: it is opened through the store's own address. */
class TransportEntryAttachment extends Model
{
    protected $fillable = ['transport_entry_id', 'file_name', 'file_type', 'file_path', 'mime', 'size'];

    protected $hidden = ['file_path'];

    /** @return BelongsTo<TransportEntry, $this> */
    public function transportEntry(): BelongsTo
    {
        return $this->belongsTo(TransportEntry::class);
    }
}
