<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PhysicalStockItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'physical_stock_id',
        'product_id',
        'variant_id',
        'system_qty',
        'counted_qty',
        'difference_qty',
        'notes',
        'line_key',
        'last_movement_id',
        'moved',
        'recount',
        'not_counted',
        'decision',
        'applied_qty',
        'reversed_at',
    ];

    protected function casts(): array
    {
        return [
            'system_qty' => 'decimal:3',
            'counted_qty' => 'decimal:3',
            'difference_qty' => 'decimal:3',
            'applied_qty' => 'decimal:3',
            'moved' => 'boolean',
            'recount' => 'boolean',
            'not_counted' => 'boolean',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PhysicalStock, $this> */
    public function physicalStock(): BelongsTo
    {
        return $this->belongsTo(PhysicalStock::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /** @return HasMany<PhysicalStockCount, $this> */
    public function counts(): HasMany
    {
        return $this->hasMany(PhysicalStockCount::class);
    }
}
