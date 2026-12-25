<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of the change log. Written by ChangeLog only, and never changed or removed from the app. */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    protected function casts(): array
    {
        return ['field_changes' => 'array', 'document' => 'array', 'amount' => 'float', 'created_at' => 'datetime'];
    }
}
