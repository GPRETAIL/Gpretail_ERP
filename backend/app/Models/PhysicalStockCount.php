<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One scan or typed count of a stock audit. Undoing it sets voided_at; the row stays. */
class PhysicalStockCount extends Model
{
    protected $fillable = ['physical_stock_id', 'physical_stock_item_id', 'barcode_id', 'quantity', 'client_key', 'counted_by', 'voided_at'];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'voided_at' => 'datetime'];
    }

    /** @return BelongsTo<PhysicalStockItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(PhysicalStockItem::class, 'physical_stock_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }
}
