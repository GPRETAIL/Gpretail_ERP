<?php

namespace App\Services\Forms;

use App\Models\InventoryEntry;
use App\Models\InventoryEntryItem;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\Tax;
use App\Models\TransportEntry;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;

/**
 * An invoice read from a picture fills the same columns as one typed on Invoice Entry and Inventory Entry, so the lists
 * show it and Edit opens it. Amounts and stock are the import's own: nothing is worked out again here.
 */
class ImportedInvoiceForm
{
    /**
     * @param  list<array{product: Product, item: InventoryEntryItem, quantity: float, rate: float, discount: float, tax_percent: float, tax_id: ?int, size: ?string, design_no: ?string, selling_price: float, mrp: float}>  $lines
     */
    public static function fill(PurchaseInvoice $invoice, TransportEntry $transportEntry, Supplier $supplier, array $lines, array $header, array $transport): void
    {
        $company = StoreQuery::table('stores')->where('id', $invoice->store_id)->value('name');
        $rates = Tax::orderByDesc('is_purchase_tax')->orderBy('id')->pluck('rate', 'id')->map(floatval(...));
        $goods = array_sum(array_map(self::goods(...), $lines));
        $billTax = $goods > 0 ? round((float) $invoice->tax_amount / $goods * 100, 2) : 0.0;
        $perLine = array_sum(array_column($lines, 'tax_percent')) > 0;
        foreach ($lines as &$line) {
            // A bill that gives its GST only at the foot: the same percent for every line.
            $line['tax_percent'] = $perLine ? $line['tax_percent'] : $billTax;
            $line['tax_id'] = $line['tax_id'] && $rates->get($line['tax_id']) === $line['tax_percent'] ? $line['tax_id'] : ($rates->search($line['tax_percent']) ?: null);
        }
        unset($line);

        $invoice->update(['transport_entry_id' => $transportEntry->id, 'master_details' => [
            'workflow' => 'warehouse_invoice', 'warehouse_items' => self::amountLines($lines, $goods, (float) $invoice->discount_amount),
            'company_name' => $company, 'supplier_name' => $supplier->name, 'entry_date' => BusinessDay::today(), 'transport_entry_id' => $transportEntry->id,
            'lr_no' => $transportEntry->lr_no, 'bundles' => $transportEntry->packages_count, 'pieces' => array_sum(array_column($lines, 'quantity')),
            'bill_value' => (float) $invoice->grand_total, 'expense_amt' => (float) ($header['other_charges'] ?? 0),
            'gross_amount' => round((float) $invoice->grand_total - (float) $invoice->round_off, 2), 'rounding' => (float) $invoice->round_off,
            'interstate' => (float) ($header['igst'] ?? 0) > 0, 'cgst' => (float) ($header['cgst'] ?? 0), 'sgst' => (float) ($header['sgst'] ?? 0), 'igst' => (float) ($header['igst'] ?? 0),
            'due_date' => $header['due_date'] ?? null, 'vehicle_no' => $transport['vehicle_no'] ?? null, 'eway_bill_no' => $transport['eway_bill_no'] ?? null,
        ]]);

        self::fillEntries($invoice, $lines, $company, $supplier->name);
    }

    private static function goods(array $line): float
    {
        return round($line['quantity'] * $line['rate'] - $line['discount'], 2);
    }

    /** Invoice Entry keeps amounts, not products: one line for each GST percent, with its share of the bill's discount. */
    private static function amountLines(array $lines, float $goods, float $billDiscount): array
    {
        $groups = [];
        foreach ($lines as $line) {
            $groups[(string) $line['tax_percent']][] = $line;
        }

        return array_values(array_map(function (array $group) use ($goods, $billDiscount): array {
            $amount = round(array_sum(array_map(self::goods(...), $group)), 2);
            $discount = $goods > 0 ? round($billDiscount * $amount / $goods, 2) : 0.0;
            $percent = $group[0]['tax_percent'];

            return ['type' => 'Amount', 'amount_on' => $amount, 'dis_perc' => $amount > 0 ? round($discount / $amount * 100, 2) : 0, 'discount' => $discount,
                'tax_id' => $group[0]['tax_id'], 'tax_perc' => $percent, 'net_amount' => round(($amount - $discount) * (1 + $percent / 100), 2)];
        }, $groups));
    }

    /** Each product has its own inventory entry, as on Inventory Entry. Their totals add up to the bill. */
    private static function fillEntries(PurchaseInvoice $invoice, array $lines, ?string $company, string $supplier): void
    {
        $withTax = fn (array $line): float => self::goods($line) * (1 + $line['tax_percent'] / 100);
        $all = array_sum(array_map($withTax, $lines));
        $left = (float) $invoice->grand_total;
        $byEntry = collect($lines)->groupBy(fn (array $line) => $line['item']->inventory_entry_id);
        $brands = StoreQuery::table('brands')->whereIn('id', array_filter(array_map(fn ($line) => $line['product']->brand_id, $lines)))->pluck('name', 'id');
        $last = $byEntry->keys()->last();
        foreach ($byEntry as $entryId => $rows) {
            ['product' => $product, 'tax_id' => $taxId, 'tax_percent' => $percent, 'rate' => $rate] = $rows[0];
            $total = $entryId === $last ? round($left, 2) : ($all > 0 ? round((float) $invoice->grand_total * $rows->sum($withTax) / $all, 2) : 0.0);
            $left -= $total;
            foreach ($rows->values() as $index => $row) {
                $margin = $row['selling_price'] - $row['rate'];
                $row['item']->update(['s_no' => $index + 1, 'size' => $row['size'], 'design_no' => $row['design_no'], 'master_details' => [
                    'qty' => $row['quantity'], 'cost' => $row['rate'], 'margin_perc' => $row['rate'] > 0 ? round($margin / $row['rate'] * 100, 2) : 0, 'margin' => round($margin, 2),
                    'mrp' => $row['mrp'], 'price' => $row['selling_price'], 'amount' => round($row['quantity'] * $row['rate'], 2), 'selling_price' => $row['selling_price'],
                    'discount_perc' => 0, 'final_price' => $row['selling_price'],
                ]]);
            }
            InventoryEntry::findOrFail($entryId)->update([
                'invoice_id' => $invoice->id, 'product_id' => $product->id, 'brand_id' => $product->brand_id, 'tax_id' => $taxId, 'total_amount' => $total,
                'master_details' => ['company_name' => $company, 'supplier_name' => $supplier, 'product_name' => $product->name, 'brand_name' => $brands[$product->brand_id] ?? null,
                    'hsn_code' => $product->hsn_code, 'buying_price' => $rate, 'p_tax' => $percent, 'discount' => round($rows->sum('discount'), 2),
                    'item_value' => round($rows->sum(self::goods(...)), 2), 'total' => $total],
            ]);
        }
    }
}
