<?php

namespace App\Services\Forms;

use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Services\Tenancy\StoreQuery;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** One explicit form contract; omitted fields never reset saved values. */
class ProductFormData
{
    private const INPUTS = [
        'name' => ['name'], 'code' => ['code'], 'sku' => ['sku'],
        'barcode' => ['barcode'],
        'category_id' => ['category_id', 'product_group_id', 'productGroup'],
        'brand_id' => ['brand_id', 'brand'], 'sales_tax_id' => ['sales_tax_id', 'salesTax', 'tax_id'],
        'purchase_tax_id' => ['purchase_tax_id', 'purchaseTax'], 'size_group_id' => ['size_group_id', 'sizeGroup'],
        'company_id' => ['company_id', 'company'], 'hsn_code' => ['hsn_code', 'hsn'], 'unit' => ['unit', 'uom'],
        'type' => ['type'], 'section' => ['section'], 'selling_mode' => ['selling_mode', 'sellingMode'],
        'barcode_mode' => ['barcode_mode', 'barcodeMode'], 'barcode_source' => ['barcode_source', 'barcodeSource'],
        'discount_mode' => ['discount_mode', 'discountMode'], 'discount_mode_value' => ['discount_mode_value', 'discountModeValue'],
        'margin_min' => ['margin_min', 'marginMin'], 'margin_max' => ['margin_max', 'marginMax'],
        'stock_holding_period' => ['stock_holding_period', 'stockHoldingPeriod'], 'purchase_plan_mode' => ['purchase_plan_mode', 'purchasePlanMode'],
        'expected_gender' => ['expected_gender', 'expectedGender'], 'dumping' => ['dumping'], 'dumping_value' => ['dumping_value', 'dumpingValue'],
        'cess' => ['cess'], 'cess_value' => ['cess_value', 'cessValue'], 'daily_price' => ['daily_price', 'dailyPrice'],
        'daily_price_value' => ['daily_price_value', 'dailyPriceValue'], 'is_core' => ['is_core', 'isCore'], 'is_core_value' => ['is_core_value', 'isCoreValue'],
        'exclude_reward' => ['exclude_reward', 'excludeReward'], 'auto_po' => ['auto_po', 'autoPO'], 'auto_po_value' => ['auto_po_value', 'autoPOValue'],
        'purchase_entry_attributes' => ['purchase_entry_attributes', 'purchaseEntryAttrs'],
        'cost_price' => ['cost_price'], 'selling_price' => ['selling_price'], 'mrp' => ['mrp'],
        'min_stock' => ['min_stock'], 'max_stock' => ['max_stock'], 'is_active' => ['active', 'is_active'],
        'description' => ['description'], 'image' => ['image'], 'pack_size' => ['pack_size', 'packSize'],
    ];

    public function prepare(Request $request, ?Product $existing = null): array
    {
        $request->validate(['pack_size' => 'nullable|integer|min:0', 'packSize' => 'nullable|integer|min:0']);
        $input = $request->all();
        $data = [];
        foreach (self::INPUTS as $field => $aliases) {
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, $input)) {
                    $data[$field] = $input[$alias];
                    break;
                }
            }
        }
        if (! $existing) {
            $data['code'] = ($data['code'] ?? null) ?: (($data['sku'] ?? null) ?: Product::pendingCode());
            $data['barcode'] = $data['barcode'] ?? $data['code'];
            $data += ['cost_price' => 0, 'selling_price' => 0, 'mrp' => 0, 'min_stock' => 0, 'max_stock' => 1000, 'is_active' => true];
            if (! array_key_exists('purchase_tax_id', $data)) {
                $data['purchase_tax_id'] = $data['sales_tax_id'] ?? null;
            }
        }
        foreach (['dumping', 'cess', 'daily_price', 'is_core', 'exclude_reward', 'auto_po', 'is_active'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = filter_var($data[$field], FILTER_VALIDATE_BOOLEAN);
            }
        }
        foreach (['cost_price', 'selling_price', 'mrp', 'min_stock', 'max_stock'] as $field) {
            if (array_key_exists($field, $data) && ($data[$field] === '' || $data[$field] === null)) {
                $data[$field] = 0;
            }
        }
        // Unit is required (default PCS): the form's UOM is optional, and a blank one used to fail the save with a
        // NOT NULL error. Blank keeps the product's current unit, or PCS for a new one.
        if (array_key_exists('unit', $data) && trim((string) $data['unit']) === '') {
            $data['unit'] = $existing?->unit ?: 'PCS';
        }
        if (array_key_exists('category_id', $data) && ! array_key_exists('category_id', $input)) {
            $group = $data['category_id'] ? StoreQuery::table('attribute_values')->where('id', $data['category_id'])
                ->whereIn('attribute_type_id', StoreQuery::table('attribute_types')->where('code', 'productgroups')->select('id'))->first() : null;
            if ($group) {
                $category = Category::firstOrCreate(['name' => $group->name], ['code' => 'PG-'.$group->id, 'is_active' => true]);
                $data['category_id'] = $category->id;
                $data['master_details'] = array_replace($existing->master_details ?? [], ['product_group_attribute_id' => $group->id]);
            } else {
                $data['master_details'] = array_replace($existing->master_details ?? [], ['product_group_attribute_id' => null]);
            }
        } elseif (array_key_exists('category_id', $data)) {
            $data['master_details'] = array_replace($existing->master_details ?? [], ['product_group_attribute_id' => null]);
        }
        foreach (['category_id' => 'categories', 'brand_id' => 'brands', 'sales_tax_id' => 'taxes', 'purchase_tax_id' => 'taxes', 'size_group_id' => 'size_groups'] as $field => $table) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            if ($data[$field] === '' || $data[$field] === null) {
                $data[$field] = null;

                continue;
            }
            $query = StoreQuery::table($table);
            $match = is_numeric($data[$field]) ? $query->where('id', $data[$field])->first()
                : $query->where(fn ($q) => $q->where('name', $data[$field])->orWhere('code', $data[$field]))->first();
            if (! $match) {
                throw ValidationException::withMessages([$field => 'Select a valid record from this store.']);
            }
            $data[$field] = $match->id;
        }
        if (array_key_exists('sales_tax_id', $data)) {
            $data['tax_id'] = $data['sales_tax_id'];
        }
        // An emptied barcode goes back to the product's own code, as for a new product.
        if ($existing && array_key_exists('barcode', $data) && blank($data['barcode'])) {
            $data['barcode'] = ($data['code'] ?? null) ?: $existing->code;
        }
        foreach (['barcode_id', 'barcodeID'] as $alias) {
            if (array_key_exists($alias, $input)) {
                $data['master_details'] = array_replace($data['master_details'] ?? $existing->master_details ?? [], ['barcode_attribute_id' => $this->barcodeAttributeId($input[$alias])]);
                break;
            }
        }
        if ($existing && $request->user()) {
            $data['updated_by'] = $request->user()->name ?: $request->user()->username;
        }

        return $data;
    }

    /** "Barcode ID" is a choice from Product Attributes (EAN13, say) that many products share: never a product's own barcode. */
    private function barcodeAttributeId(mixed $value): ?int
    {
        if (blank($value)) {
            return null;
        }
        $choices = AttributeValue::query()
            ->whereIn('attribute_type_id', StoreQuery::table('attribute_types')->where('code', 'barcodeid')->select('id'));
        $id = (is_numeric($value) ? (clone $choices)->where('id', $value)->value('id') : null)
            ?? $choices->where(fn ($q) => $q->where('name', $value)->orWhere('code', $value))->value('id');
        if (! $id) {
            throw ValidationException::withMessages(['barcode_id' => "Barcode ID \"{$value}\" is not in Product Attributes. Add it there first, or enter a printed barcode number as the Barcode."]);
        }

        return (int) $id;
    }
}
