<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PhysicalStock extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'audit_no',
        'audit_date',
        'status',
        'scope',
        'blind',
        'uncounted',
        'reason',
        'submitted_at',
        'submitted_by',
        'approved_at',
        'approved_by',
        'reversed_at',
        'reversed_by',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'audit_date' => 'date',
            'scope' => 'array',
            'blind' => 'boolean',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return HasMany<PhysicalStockItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PhysicalStockItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return HasMany<PhysicalStockCount, $this> */
    public function counts(): HasMany
    {
        return $this->hasMany(PhysicalStockCount::class);
    }
}
