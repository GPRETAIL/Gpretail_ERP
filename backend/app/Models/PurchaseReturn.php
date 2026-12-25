<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseReturn extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'supplier_id',
        'purchase_invoice_id',
        'return_no',
        'return_date',
        'type',
        'mode',
        'stock_location',
        'ship_to_store_id',
        'agent_id',
        'transport_id',
        'tax_id',
        'lr_no',
        'lr_date',
        'subtotal',
        'discount_amount',
        'packing_price',
        'packing_tax_amount',
        'tax_amount',
        'total_amount',
        'reason',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'return_date' => 'date',
            'lr_date' => 'date',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'packing_price' => 'decimal:2',
            'packing_tax_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<PurchaseInvoice, $this> */
    public function purchaseInvoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class);
    }

    /** @return BelongsTo<Transport, $this> */
    public function transport(): BelongsTo
    {
        return $this->belongsTo(Transport::class);
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** @return BelongsTo<Tax, $this> */
    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class);
    }

    /** @return BelongsTo<Store, $this> */
    public function shipTo(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'ship_to_store_id');
    }

    /** @return HasMany<PurchaseReturnItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
