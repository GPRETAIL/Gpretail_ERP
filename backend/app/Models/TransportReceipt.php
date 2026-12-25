<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransportReceipt extends Model
{
    use HasFactory;

    protected $fillable = [
        'transport_entry_id',
        'receipt_no',
        'receipt_date',
        'received_by_id',
        'received_by_name',
        'security_inward_no',
        'security_inward_date',
        'bundles',
        'boxes',
        'weight',
        'freight',
        'loading_charge_amount',
        'loading_charge_paid',
        'freight_charge_amount',
        'freight_charge_paid',
        'other_charges',
        'total_charges',
        'items',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date',
            'security_inward_date' => 'date',
            'loading_charge_paid' => 'boolean',
            'freight_charge_paid' => 'boolean',
            'items' => 'array',
        ];
    }

    /** @return BelongsTo<TransportEntry, $this> */
    public function transportEntry(): BelongsTo
    {
        return $this->belongsTo(TransportEntry::class);
    }
}
