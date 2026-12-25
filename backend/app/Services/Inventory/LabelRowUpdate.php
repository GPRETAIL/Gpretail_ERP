<?php

namespace App\Services\Inventory;

use App\Models\AttributeValue;
use App\Models\Barcode;
use App\Models\Brand;
use App\Models\DirectPurchase;
use App\Models\DirectPurchaseItem;
use App\Models\InventoryEntry;
use App\Models\InventoryEntryItem;
use App\Models\Product;
use App\Services\Settings\ChangeLog;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Warehouse > Barcode, "Update" on one row: the goods, their style details and the price on their labels. The MRP
 * typed there is a selling price, so what the goods cost is never touched.
 */
class LabelRowUpdate
{
    private const GOODS = ['productId', 'brandId', 'colorId', 'size', 'designNo'];

    /** The page's names => the columns of an inventory entry. */
    private const STYLE = ['styleId' => 'style_id', 'materialId' => 'material_id', 'patternId' => 'pattern_id', 'sleeveId' => 'sleeve_id', 'fitId' => 'fit_id', 'typeId' => 'type_id'];

    public function __construct(private readonly VariantResolverService $variants) {}

    /** @return array{mrp: float, sellingPrice: float, discountPerc: float, finalPrice: float} what the row and its labels hold now */
    public function save(array $data): array
    {
        $this->ownRecords($data);

        return empty($data['directPurchaseItemId']) ? $this->inventoryRow($data) : $this->purchaseRow($data);
    }

    private function purchaseRow(array $data): array
    {
        $line = DirectPurchaseItem::find($data['directPurchaseItemId']);
        $purchase = $line ? DirectPurchase::find($line->direct_purchase_id) : null;
        $index = $data['jumpDetailIndex'] ?? null;
        $sizes = $line->jump_details ?? [];
        abort_if(! $purchase || ($index !== null && ! isset($sizes[$index])), 404, 'This row is no longer on the purchase. Open the page again.');

        return ChangeLog::edit($purchase, function () use ($data, $line, $purchase, $index, $sizes) {
            $labels = Barcode::where('direct_purchase_item_id', $line->id)->when($index !== null, fn ($q) => $q->where('jump_detail_index', $index))->orderBy('id')->get();
            $size = $index === null ? null : $sizes[$index];
            $goods = $this->changedGoods($data, [
                'productId' => $size['productId'] ?? $line->product_id, 'brandId' => $size['brandId'] ?? $line->brand_id,
                'colorId' => $size['colorId'] ?? $line->color_id, 'size' => $size['size'] ?? $line->size,
                'designNo' => $size['designNo'] ?? $size['design_no'] ?? $line->design_no,
            ]);
            if ($goods && ($labels->isNotEmpty() || $purchase->stock_applied)) {
                $this->refuse('Direct Purchase');
            }
            $details = array_intersect_key($data, self::STYLE);

            if ($size === null) {
                $price = $this->price($data, (float) $line->price, (float) $line->price, (float) ($line->label_details['discountPerc'] ?? 0));
                $line->fill([
                    'product_id' => $goods['productId'] ?? $line->product_id, 'brand_id' => $goods['brandId'] ?? $line->brand_id,
                    'color_id' => $goods['colorId'] ?? $line->color_id, 'size' => $goods['size'] ?? $line->size, 'design_no' => $goods['designNo'] ?? $line->design_no,
                    'label_details' => [...$line->label_details ?? [], ...$details, 'discountPerc' => $price['discountPerc']],
                ]);
                if ($goods) {
                    $line->product_name = Product::whereKey($line->product_id)->value('name') ?? $line->product_name;
                    $line->brand_name = Brand::whereKey($line->brand_id)->value('name') ?? $line->brand_name;
                    $line->color_name = AttributeValue::whereKey($line->color_id)->value('name') ?? $line->color_name;
                    // The variant its goods go into stock as, once its labels are made.
                    $line->variant_id = $this->variants->resolve((int) $line->product_id, $line->brand_id ? (int) $line->brand_id : null,
                        $line->size, $line->color_id ? (int) $line->color_id : null, $line->design_no)->id;
                }
                if ((float) $line->price !== $price['mrp']) {
                    $line->fill($this->repriced($line, $price['mrp']));
                }
            } else {
                $mrp = (float) ($size['mrp'] ?? $size['sellingPrice'] ?? 0);
                $price = $this->price($data, $mrp, $mrp, (float) ($size['saleDiscountPerc'] ?? 0));
                $sizes[$index] = [...$size, ...$goods, ...$details, 'mrp' => $price['mrp'], 'saleDiscountPerc' => $price['discountPerc'], 'final' => $price['finalPrice']];
                $line->jump_details = $sizes;
                if ($mrp !== $price['mrp']) {
                    // The line shows its sizes together: their value, and the average price of one piece.
                    $value = round(collect($sizes)->sum(fn ($row) => (float) ($row['mrp'] ?? 0) * (float) ($row['qty'] ?? 0)), 2);
                    $qty = collect($sizes)->sum(fn ($row) => (float) ($row['qty'] ?? 0));
                    $line->fill(['price' => $qty > 0 ? round($value / $qty, 2) : $line->price, 'amount' => $value, 'total_price' => $value]);
                }
            }
            $line->save();
            $this->relabel($labels, $price);

            return $price;
        });
    }

    private function inventoryRow(array $data): array
    {
        $item = InventoryEntryItem::find($data['inventoryItemId']);
        $entry = $item ? InventoryEntry::find($item->inventory_entry_id) : null;
        abort_unless((bool) $entry, 404, 'This row is no longer on the inventory entry. Open the page again.');

        return ChangeLog::edit($entry, function () use ($data, $item, $entry) {
            // These goods went into stock when the entry was saved.
            if ($this->changedGoods($data, ['productId' => $item->product_id, 'brandId' => $entry->brand_id, 'colorId' => $entry->color_id, 'size' => $item->size, 'designNo' => $item->design_no])) {
                $this->refuse('Inventory Entry');
            }
            foreach (array_intersect_key(self::STYLE, $data) as $name => $column) {
                $entry->{$column} = $data[$name];
            }
            $entry->save();

            $row = $item->master_details ?? [];
            $price = $this->price($data, (float) ($row['mrp'] ?? 0), (float) ($row['selling_price'] ?? $row['price'] ?? 0), (float) ($row['discount_perc'] ?? 0));
            if ((float) ($row['mrp'] ?? 0) !== $price['mrp']) {
                $cost = (float) $item->unit_price;
                $row = [...$row, 'mrp' => $price['mrp'], 'price' => $price['sellingPrice'], 'selling_price' => $price['sellingPrice'],
                    'margin' => round($price['sellingPrice'] - $cost, 2), 'margin_perc' => $cost > 0 ? round(($price['sellingPrice'] - $cost) / $cost * 100, 2) : 0];
            }
            $item->master_details = [...$row, 'discount_perc' => $price['discountPerc'], 'final_price' => $price['finalPrice']];
            $item->save();
            $this->relabel(Barcode::where('inventory_item_id', $item->id)->orderBy('id')->get(), $price);

            return $price;
        });
    }

    /**
     * The row's prices with the MRP and discount typed; a blank one stays as it was. An inventory entry's selling price
     * leaves the tax out of the MRP, so it moves in step with it.
     *
     * @return array{mrp: float, sellingPrice: float, discountPerc: float, finalPrice: float}
     */
    private function price(array $data, float $mrp, float $selling, float $discount): array
    {
        $new = round((float) ($data['mrp'] ?? 0), 2) ?: $mrp;
        $discount = round((float) ($data['discountPerc'] ?? $discount), 2);

        return ['mrp' => $new, 'sellingPrice' => $mrp > 0 && $selling > 0 ? round($selling * $new / $mrp, 2) : $new,
            'discountPerc' => $discount, 'finalPrice' => round($new * (1 - $discount / 100), 2)];
    }

    /** The line at another selling price, by the purchase form's own rules (computeDirectPurchaseItem): its cost stays. */
    private function repriced(DirectPurchaseItem $line, float $price): array
    {
        $product = Product::with(['purchaseTax:id,rate', 'tax:id,rate'])->find($line->product_id, ['id', 'purchase_tax_id', 'tax_id']);
        $tax = 1 + (float) (($product?->purchaseTax ?? $product?->tax)->rate ?? 0) / 100;
        $amount = max(0, round((float) $line->qty * $price - (float) $line->discount * $tax, 2));
        $cost = (float) $line->cost;

        return ['price' => $price, 'amount' => $amount, 'total_price' => $amount,
            'margin_perc' => $cost > 0 ? round(($price / $tax - $cost) / $cost * 100, 2) : $line->margin_perc];
    }

    /** The price on printed labels is what the counter sells at, so a change of it goes into the change log. */
    private function relabel(Collection $labels, array $price): void
    {
        if (! $first = $labels->first()) {
            return;
        }
        $money = fn ($value) => number_format((float) $value, 2, '.', '');
        $changes = [];
        foreach (['MRP' => [$first->mrp, $price['mrp']], 'Discount %' => [$first->discount_perc, $price['discountPerc']]] as $field => [$from, $to]) {
            if ($money($from) !== $money($to)) {
                $changes[] = ChangeLog::change($field, $money($from), $money($to));
            }
        }
        if ($changes) {
            $more = $labels->count() - 1;
            ChangeLog::write('changed', 'barcodes', (int) $first->id, trim("{$first->barcode} {$first->product_name}").($more ? " and {$more} more" : ''), $changes);
        }
        Barcode::whereKey($labels->pluck('id')->all())->update(['mrp' => $price['mrp'], 'selling_price' => $price['sellingPrice'],
            'discount_perc' => $price['discountPerc'], 'final_price' => $price['finalPrice']]);
    }

    /** What was typed for the goods and is not what they are; a blank box leaves them as they are. */
    private function changedGoods(array $data, array $now): array
    {
        return array_filter(array_intersect_key($data, array_flip(self::GOODS)),
            fn ($value, $name) => ! in_array(trim((string) $value), ['', '-', trim((string) $now[$name])], true), ARRAY_FILTER_USE_BOTH);
    }

    private function refuse(string $page): never
    {
        throw ValidationException::withMessages(['productId' => "These goods have labels or are in stock already. Change their product, brand, size, colour or design in {$page}."]);
    }

    private function ownRecords(array $data): void
    {
        $values = array_unique(array_filter([$data['colorId'] ?? null, ...array_values(array_intersect_key($data, self::STYLE))]));
        if ((! empty($data['productId']) && ! Product::whereKey($data['productId'])->exists()) || (! empty($data['brandId']) && ! Brand::whereKey($data['brandId'])->exists())
            || AttributeValue::whereKey($values)->count() !== count($values)) {
            throw ValidationException::withMessages(['productId' => 'Choose a product, brand, colour and style saved in this store.']);
        }
    }
}
