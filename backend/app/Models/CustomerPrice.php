<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/** A customer's special price for a product, or for one variant of it. */
class CustomerPrice extends Model
{
    protected $fillable = ['store_id', 'customer_id', 'product_id', 'variant_id', 'price', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['price' => 'float', 'product_id' => 'integer', 'variant_id' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /** "productId:variantId" (variant 0 for the product row) => price, for one customer. */
    public static function priceMap(?int $customerId): Collection
    {
        if (! $customerId) {
            return collect();
        }

        return static::where('customer_id', $customerId)->get(['product_id', 'variant_id', 'price'])
            ->mapWithKeys(fn (self $row) => [$row->product_id.':'.((int) $row->variant_id) => (float) $row->price]);
    }

    /** The special price for a line: its variant's row, else the product's row, else null. */
    public static function lookup(Collection $map, int $productId, ?int $variantId): ?float
    {
        return $map->get($productId.':'.((int) $variantId)) ?? $map->get($productId.':0');
    }
}
