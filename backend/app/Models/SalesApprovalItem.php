<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesApprovalItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'sales_approval_id',
        'product_id',
        'variant_id',
        'barcode_id',
        'quantity',
        'price',
        'discount',
        'tax_rate',
        'tax_inclusive',
        'status',
        'sales_man_id',
        'sales_man_name',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'price' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_inclusive' => 'boolean',
        ];
    }

    /** @return BelongsTo<SalesApproval, $this> */
    public function salesApproval(): BelongsTo
    {
        return $this->belongsTo(SalesApproval::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Barcode, $this> */
    public function label(): BelongsTo
    {
        return $this->belongsTo(Barcode::class, 'barcode_id');
    }
}
