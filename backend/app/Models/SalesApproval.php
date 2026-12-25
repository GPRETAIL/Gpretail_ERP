<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesApproval extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'customer_id',
        'customer_name',
        'customer_mobile',
        'approval_no',
        'approval_date',
        'valid_until',
        'total_amount',
        'status',
        'pos_sale_id',
        'decided_by',
        'decided_at',
        'created_by',
        'is_credit',
        'igst',
        'place_of_supply_state_id',
    ];

    protected function casts(): array
    {
        return [
            'is_credit' => 'boolean',
            'igst' => 'boolean',
            'approval_date' => 'date',
            'valid_until' => 'date',
            'decided_at' => 'datetime',
            'total_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<SalesApprovalItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SalesApprovalItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The bill the sales user created from this request once it was approved.
     *
     * @return BelongsTo<PosSale, $this>
     */
    public function posSale(): BelongsTo
    {
        return $this->belongsTo(PosSale::class);
    }
}
