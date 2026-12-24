<?php

namespace App\Services\Documents;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds the store's own product for each line read from a bill. Only the same name counts (capitals, spaces and
 * hyphens aside) or the exact code or barcode: "DONGA" must not take the stock and prices of "13 DONGA".
 */
class InvoiceProductMatcher
{
    /** Each line with 'product' (its current prices and its sizes), or null when the store does not have it yet. */
    public function match(array $items): array
    {
        $names = array_values(array_unique(array_filter(array_map(fn ($item) => trim((string) ($item['description'] ?? '')), $items), fn ($name) => $name !== '')));
        if ($names === []) {
            return $items;
        }
        $products = Product::query()->where('is_active', true)->where('is_service', false)
            ->where(fn ($q) => $q->whereIn(DB::raw("LOWER(REPLACE(REPLACE(name, ' ', ''), '-', ''))"), array_map(self::key(...), $names))
                ->orWhereIn('code', $names)->orWhereIn('barcode', $names))
            ->orderBy('id')->get(['id', 'name', 'code', 'barcode', 'selling_price', 'mrp']);
        $sizes = $this->sizes($products->pluck('id')->all());

        return array_map(function (array $item) use ($products, $sizes) {
            $name = trim((string) ($item['description'] ?? ''));
            $product = $name === '' ? null : ($products->first(fn (Product $p) => $p->name === $name)
                ?? $products->first(fn (Product $p) => self::key($p->name) === self::key($name))
                ?? $products->first(fn (Product $p) => in_array(mb_strtolower($name), [mb_strtolower((string) $p->code), mb_strtolower((string) $p->barcode)], true)));

            return $item + ['product' => $product ? [
                'id' => $product->id, 'name' => $product->name, 'code' => $product->code, 'selling_price' => (float) $product->selling_price,
                'mrp' => (float) $product->mrp, 'sizes' => $sizes->get($product->id, collect())->values(),
            ] : null];
        }, $items);
    }

    /**
     * The sizes (variants) of these products as a Size picker lists them, grouped by product.
     *
     * @param  list<int>  $productIds
     * @return Collection<int, Collection<int, array{id: int, label: string}>>
     */
    public function sizes(array $productIds): Collection
    {
        return ProductVariant::with('size:id,name')->whereIn('product_id', $productIds)->orderBy('id')->get()
            ->groupBy('product_id')
            ->map(fn (Collection $variants) => $variants->map(fn (ProductVariant $v) => ['id' => $v->id, 'label' => collect([$v->size?->name, $v->design_no ? 'Design '.$v->design_no : null, $v->sku])
                ->filter()->unique()->implode(' · ') ?: 'Variant #'.$v->id]));
    }

    private static function key(string $name): string
    {
        return mb_strtolower(str_replace([' ', '-'], '', $name));
    }
}
