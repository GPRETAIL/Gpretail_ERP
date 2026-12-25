<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use App\Models\DirectPurchase;
use App\Models\DirectPurchaseItem;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Services\Accounting\SupplierPaymentWriter;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\DirectPurchaseStock;
use App\Services\Inventory\PurchaseOrderReceipts;
use App\Services\Inventory\VariantResolverService;
use App\Services\Settings\ChangeLog;
use App\Support\BusinessDay;
use App\Support\GroupAggregationService;
use App\Support\ImportDate;
use App\Support\ImportNumber;
use App\Support\ListSearch;
use App\Support\PaginationService;
use App\Support\Sales\LineTax;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DirectPurchaseController extends Controller
{
    public function __construct(
        private readonly DirectPurchaseStock $purchaseStock,
        private readonly VariantResolverService $variantResolver,
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    /** Brand + Size + Colour + Design → the real ProductVariant this line belongs to. */
    private function resolveVariantId(array $itemData): ?int
    {
        if (! $itemData['product_id']) {
            return null;
        }

        $variant = $this->variantResolver->resolve(
            productId: (int) $itemData['product_id'],
            brandId: $itemData['brand_id'] ? (int) $itemData['brand_id'] : null,
            sizeName: $itemData['size'] ?? null,
            colorId: $itemData['color_id'] ? (int) $itemData['color_id'] : null,
            designNo: $itemData['design_no'] ?? null,
        );

        return $variant->id;
    }

    private function filteredQuery(Request $request, bool $forGrouping = false)
    {
        $query = DirectPurchase::with([
            'company',
            'store',
            'supplier',
            'transport',
            'items.product',
            'items.brand',
            'items.color',
        ]);

        // withCount() adds a correlated-subquery SELECT column (barcodes_count) to every row --
        // groupedSummary() below replaces the SELECT with a GROUP BY aggregate, and that subquery
        // column isn't part of the GROUP BY, which trips ONLY_FULL_GROUP_BY. Not needed for a
        // group-value/count summary anyway, so it's skipped there.
        if (! $forGrouping) {
            $query->withCount('barcodes');
        }

        $storeId = $request->header('X-Company-Scope-Id');
        if ($storeId && $storeId !== 'all') {
            $query->where(function ($q) use ($storeId) {
                $q->where('store_id', $storeId)
                    ->orWhere('company_id', $storeId);
            });
        }

        ListSearch::apply($query, $request, [
            'id' => 'id', 'invoice_no' => 'invoice_no', 'purchase_no' => 'purchase_no', 'lr_no' => 'lr_no', 'bundles' => 'bundles',
            'company' => ['company_name', 'company.name'], 'supplier' => ['supplier_name', 'supplier.name'], 'transport' => ['transport_name', 'transport.name'],
            // The page shows "Invoice Completed" for invoice_completed.
            'status' => fn ($q, string $text) => $q->where('invoice_workflow_status', 'like', '%'.str_replace(' ', '_', $text).'%'),
            'gross' => 'bill_value', 'tax' => 'tax_amount', 'total' => 'total',
            'invoice_date' => ListSearch::day('invoice_date'), 'lr_date' => ListSearch::day('lr_date'), 'created_at' => ListSearch::savedOn('created_at'),
        ], ['invoice_no', 'purchase_no', 'supplier', 'company', 'lr_no', 'transport']);

        if ($request->filled('company_id')) {
            $query->where('company_id', (int) $request->input('company_id'));
        }

        // The supplier's own page (mobile): only this supplier's purchase bills.
        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', (int) $request->input('supplier_id'));
        }

        if ($request->filled('from') && $request->filled('to')) {
            $query->whereBetween('purchase_date', [
                Carbon::parse($request->input('from'))->startOfDay(),
                Carbon::parse($request->input('to'))->endOfDay(),
            ]);
        }

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request, forGrouping: true), 'direct_purchases', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        if ($request->boolean('all') || $request->input('limit') == 500 || $request->input('limit') == 1000) {
            // Up to 2,000 purchases at once: whole product and supplier records per line ran the server out of memory.
            $lean = ['company:id,name', 'store:id,name', 'supplier:id,name', 'transport:id,name'];
            [$purchases, $whole] = WholeList::read($query->setEagerLoads([])->with($request->input('view') === 'summary' ? $lean
                : [...$lean, 'items.product:id,name,code,hsn_code', 'items.brand:id,name', 'items.color:id,name']), $request, ['id' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $purchases,
                ...$whole,
            ]);
        }

        $paginated = $this->paginationService->paginate($query, 'direct_purchases', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'allowed_sorts' => ['id', 'purchase_date', 'purchase_no', 'invoice_no', 'total_amount', 'created_at'],
        ]);

        return response()->json($paginated);
    }

    public function show(int|string $id)
    {
        $purchase = DirectPurchase::with([
            'company',
            'store',
            'supplier',
            'transport',
            // The form works out each line's tax again on an edit, so it needs the product's purchase tax.
            'items.product.purchaseTax:id,name,rate,purchase_cost_includes_tax',
            'items.product.tax:id,name,rate,purchase_cost_includes_tax',
            'items.brand',
            'items.color',
        ])->withCount('barcodes')->find($id);

        if (! $purchase) {
            return response()->json([
                'success' => false,
                'message' => 'Direct purchase not found',
            ], 404);
        }

        $this->attachSellThrough($purchase);

        return response()->json([
            'success' => true,
            'data' => $purchase,
        ]);
    }

    /**
     * Answers "how much of this invoice has sold vs. remains" per line -
     * the batch(es) this purchase's variant(s) created via StockService,
     * summed. Only meaningful once the purchase has reached Completed and
     * actually applied stock; before that no batch exists yet.
     */
    private function attachSellThrough(DirectPurchase $purchase): void
    {
        $sellThrough = $this->purchaseStock->sellThrough($purchase);

        $purchase->items->each(function ($item) use ($sellThrough) {
            $item->setAttribute('sell_through', $item->variant_id ? ($sellThrough->get((int) $item->variant_id) ?? null) : null);
        });
    }

    public function store(Request $request)
    {
        $data = $this->normalizeInput($request);

        $validator = Validator::make($data, [
            'supplier_id' => 'required',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.qty' => 'required|numeric|min:0.001',
            ...self::PAYMENT_RULES,
            'paid_now' => 'required_if:payment_type,PART|nullable|numeric|min:0',
            'paid_by' => 'required_if:payment_type,PART|nullable|in:'.implode(',', SupplierPaymentWriter::MODES),
            'cheque_no' => 'nullable|string|max:100',
            'cheque_date' => 'nullable|date',
        ], self::PAYMENT_MESSAGES);
        $validator->after(function ($validator) use ($data) {
            $payment = $this->paymentNow($data);
            if ($data['payment_type'] === 'PART' && ($payment['amount'] <= 0 || $payment['amount'] >= $data['total'])) {
                $validator->errors()->add('paid_now', 'Enter the amount paid now: more than 0 and less than the bill total.');
            }
            if ($payment['amount'] > 0 && $payment['mode'] === 'CHEQUE' && ! $data['cheque_no']) {
                $validator->errors()->add('cheque_no', 'Enter the cheque number.');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $receipts = app(PurchaseOrderReceipts::class);
        $order = $receipts->resolve($data['purchase_order_id'], (int) ($data['company_id'] ?: ($request->user()->store_id ?? 1)), $data['supplier_id']);

        $directPurchase = DB::transaction(function () use ($data, $request, $order, $receipts) {
            $user = $request->user();
            $storeId = $data['company_id'] ?: ($user->store_id ?? 1);

            $purchaseNo = DocumentNumberService::resolve($request, (int) $storeId, 'PUR');

            $purchase = DirectPurchase::create([
                'store_id' => $storeId,
                'company_id' => $data['company_id'] ?: $storeId,
                'company_name' => $data['company_name'],
                'supplier_id' => $data['supplier_id'],
                'supplier_name' => $data['supplier_name'],
                'purchase_no' => $purchaseNo,
                'purchase_type' => $data['purchase_type'],
                'po_no' => $data['po_no'] ?: $order?->po_no,
                'purchase_order_id' => $order?->id,
                'transport_id' => $data['transport_id'],
                'transport_name' => $data['transport_name'],
                'lr_no' => $data['lr_no'],
                'lr_date' => $data['lr_date'],
                'bundles' => $data['bundles'],
                'retail_location' => $data['retail_location'],
                'purchase_date' => $data['invoice_date'] ?: now()->toDateString(),
                'invoice_no' => $data['invoice_no'] ?: $purchaseNo,
                'invoice_date' => $data['invoice_date'] ?: now()->toDateString(),
                'igst' => $data['igst'],
                'i_discount' => $data['i_discount'],
                'tax_type_id' => $data['tax_type_id'],
                'tax_type_name' => $data['tax_type_name'],
                'tax_value' => $data['tax_value'],
                'tax_discount' => $data['tax_discount'],
                'tax_lines' => $data['tax_lines'],
                'bill_value' => $data['bill_value'],
                'other_charges' => $data['other_charges'],
                'bill_tax' => $data['bill_tax'],
                'pur_discount_perc' => $data['pur_discount_perc'],
                'pur_discount' => $data['pur_discount'],
                'total' => $data['total'],
                'total_qty' => $data['total_qty'],
                'subtotal' => $data['bill_value'],
                'tax_amount' => $data['tax_amount'],
                'discount_amount' => $data['pur_discount'],
                'total_amount' => $data['total'],
                'paid_amount' => 0,
                'payment_status' => 'UNPAID',
                'payment_type' => $data['payment_type'],
                'credit_days' => $data['credit_days'],
                'due_date' => $this->dueDate($data['payment_type'], $data['credit_days'], $data['invoice_date']),
                'status' => 'COMPLETED',
                'invoice_workflow_status' => $data['invoice_workflow_status'],
                'created_by' => $user->id ?? 1,
            ]);

            foreach ($data['items'] as $index => $itemData) {
                DirectPurchaseItem::create([
                    'direct_purchase_id' => $purchase->id,
                    's_no' => $itemData['s_no'] ?: ($index + 1),
                    'product_id' => $itemData['product_id'],
                    'product_name' => $itemData['product_name'],
                    'brand_id' => $itemData['brand_id'],
                    'brand_name' => $itemData['brand_name'],
                    'size' => $itemData['size'],
                    'color_id' => $itemData['color_id'],
                    'color_name' => $itemData['color_name'],
                    'design_no' => $itemData['design_no'],
                    'hsn_code' => $itemData['hsn_code'],
                    'variant_id' => $this->resolveVariantId($itemData),
                    'quantity' => $itemData['qty'],
                    'qty' => $itemData['qty'],
                    'cost_price' => $itemData['cost'],
                    'cost' => $itemData['cost'],
                    'entered_cost' => $itemData['entered_cost'] ?? null,
                    'tax_id' => $itemData['tax_id'] ?? null,
                    'tax_amount' => $itemData['tax_amount'] ?? 0,
                    'discount' => $itemData['discount'] ?? 0,
                    'margin_perc' => $itemData['margin_perc'] ?? 0,
                    'price' => $itemData['price'] ?? 0,
                    'amount' => $itemData['amount'] ?? 0,
                    'total_price' => $itemData['amount'] ?? 0,
                    'jump_change_price' => $itemData['jump_change_price'] ?? false,
                    'jump_details' => $itemData['jump_details'] ?? null,
                ]);

                // Stock is deliberately NOT applied here - a purchase starts
                // as pure paperwork (LR/invoice/items). It only becomes real,
                // sellable inventory once the purchase reaches "Completed"
                // (see update()) - goods that haven't been barcoded/verified
                // yet shouldn't show up as available stock anywhere.
                $this->propagatePricingToProduct(
                    (int) $itemData['product_id'],
                    (float) $itemData['cost'],
                    (float) $itemData['price'],
                );
            }
            $receipts->sync($order?->id);

            // Paid now (cash, cheque, UPI, bank, or part of it): a supplier payment against this bill, as Finance > Supplier Payment records one.
            $payment = $this->paymentNow($data);
            if ($payment['amount'] > 0 && $purchase->supplier_id) {
                app(SupplierPaymentWriter::class)->save($request, (int) $storeId, [
                    'supplier_id' => (int) $purchase->supplier_id, 'amount' => $payment['amount'], 'payment_mode' => $payment['mode'],
                    'payment_date' => $data['invoice_date'] ?: null, 'reference_no' => $data['cheque_no'], 'cheque_date' => $data['cheque_date'],
                    'notes' => 'Paid with direct purchase '.$purchase->purchase_no,
                    'allocations' => [['invoice_type' => 'direct', 'id' => $purchase->id, 'amount' => $payment['amount']]],
                ]);
                $purchase->refresh();
            }

            return $purchase;
        });

        return response()->json([
            'success' => true,
            'message' => 'Direct purchase saved successfully',
            'data' => $directPurchase->load(['company', 'supplier', 'transport', 'items.product', 'items.brand', 'items.color']),
        ], 201);
    }

    public function update(Request $request, int|string $id)
    {
        $purchase = DirectPurchase::find($id);

        if (! $purchase) {
            return response()->json([
                'success' => false,
                'message' => 'Direct purchase not found',
            ], 404);
        }

        $data = $this->normalizeInput($request);
        $raw = $request->all();

        // A partial PATCH (e.g. the Warehouse Dashboard's Complete action or
        // Barcode Generation's Save, both of which send only
        // {invoiceWorkflowStatus: ...}) must not blank out every other field
        // - normalizeInput() fills unsent fields with defaults (null/0/[])
        // for store()'s benefit, which previously got written here verbatim
        // on every update() call regardless of whether the caller sent them.
        $hasAny = fn (array $keys) => collect($keys)->contains(fn ($k) => array_key_exists($k, $raw));

        $updates = [];
        $fieldKeys = [
            'company_name' => ['companyName', 'company_name'],
            'supplier_id' => ['supplierId', 'supplier_id'],
            'supplier_name' => ['supplierName', 'supplier_name'],
            'purchase_type' => ['purchaseType', 'purchase_type'],
            'po_no' => ['poNo', 'po_no'],
            'transport_id' => ['transportId', 'transport_id'],
            'transport_name' => ['transportName', 'transport_name'],
            'lr_no' => ['lrNo', 'lr_no'],
            'lr_date' => ['lrDate', 'lr_date'],
            'bundles' => ['bundles'],
            'retail_location' => ['retailLocation', 'retail_location'],
            'igst' => ['igst'],
            'i_discount' => ['iDiscount', 'i_discount'],
            'tax_type_id' => ['taxTypeId', 'tax_type_id'],
            'tax_type_name' => ['taxTypeName', 'tax_type_name'],
            'tax_value' => ['taxValue', 'tax_value'],
            'tax_discount' => ['taxDiscount', 'tax_discount'],
            'tax_lines' => ['taxLines', 'tax_lines'],
            'bill_value' => ['billValue', 'bill_value'],
            'other_charges' => ['otherCharges', 'other_charges'],
            'bill_tax' => ['billTax', 'bill_tax'],
            'pur_discount_perc' => ['purDiscountPerc', 'pur_discount_perc'],
            'pur_discount' => ['purDiscount', 'pur_discount'],
            'total' => ['total'],
            'invoice_workflow_status' => ['invoiceWorkflowStatus', 'invoice_workflow_status'],
            'payment_type' => ['paymentType', 'payment_type'],
            'credit_days' => ['creditDays', 'credit_days'],
        ];
        foreach ($fieldKeys as $column => $keys) {
            if ($hasAny($keys)) {
                $updates[$column] = $data[$column];
            }
        }
        // Terms can change after saving; money paid later is recorded in Finance > Supplier Payment.
        if ($hasAny(['paymentType', 'payment_type', 'creditDays', 'credit_days', 'invoiceDate', 'invoice_date'])) {
            $terms = Validator::make($data, self::PAYMENT_RULES, self::PAYMENT_MESSAGES);
            if ($terms->fails()) {
                return response()->json(['success' => false, 'message' => $terms->errors()->first(), 'errors' => $terms->errors()], 422);
            }
            $type = $updates['payment_type'] ?? $purchase->payment_type;
            $days = array_key_exists('credit_days', $updates) ? $updates['credit_days'] : $purchase->credit_days;
            $updates['due_date'] = $this->dueDate($type, $days, $updates['invoice_date'] ?? $purchase->invoice_date);
        }
        if ($hasAny(['companyId', 'company_id'])) {
            $updates['company_id'] = $data['company_id'] ?: $purchase->company_id;
        }
        if ($hasAny(['invoiceNo', 'invoice_no'])) {
            $updates['invoice_no'] = $data['invoice_no'] ?: $purchase->invoice_no;
        }
        if ($hasAny(['invoiceDate', 'invoice_date'])) {
            $updates['invoice_date'] = $data['invoice_date'] ?: $purchase->invoice_date;
            $updates['purchase_date'] = $data['invoice_date'] ?: $purchase->purchase_date;
        }
        // These financial totals mirror the header inputs above (bill_value/
        // pur_discount/total), not something computed independently - update
        // them together whenever any of those were actually sent.
        if ($hasAny(['billValue', 'bill_value', 'purDiscount', 'pur_discount', 'total', 'taxAmount', 'tax_amount'])) {
            $updates['subtotal'] = $data['bill_value'];
            $updates['tax_amount'] = $data['tax_amount'];
            $updates['discount_amount'] = $data['pur_discount'];
            $updates['total_amount'] = $data['total'];
        }

        // Received against a purchase order: what this purchase brings in counts toward that order's lines.
        $receipts = app(PurchaseOrderReceipts::class);
        $previousOrderId = $purchase->purchase_order_id;
        if ($hasAny(['purchaseOrderId', 'purchase_order_id'])) {
            $order = $receipts->resolve($data['purchase_order_id'], (int) $purchase->store_id, $updates['supplier_id'] ?? $purchase->supplier_id, $previousOrderId);
            $updates['purchase_order_id'] = $order?->id;
            if ($order && ! ($updates['po_no'] ?? $purchase->po_no)) {
                $updates['po_no'] = $order->po_no;
            }
        } elseif (isset($updates['supplier_id']) && $previousOrderId && (int) $updates['supplier_id'] !== (int) $purchase->supplier_id) {
            $updates['purchase_order_id'] = null; // Another supplier's goods do not deliver this order.
        }

        $itemsProvided = $request->has('items');
        if ($itemsProvided) {
            $updates['total_qty'] = $data['total_qty'];
        }

        try {
            $purchase = ChangeLog::edit($purchase, function () use ($purchase, $data, $updates, $itemsProvided, $request, $receipts, $previousOrderId) {
                // Read again under a lock: its goods may have gone into stock, or it may be deleted, since it was read above.
                $purchase = DirectPurchase::whereKey($purchase->id)->lockForUpdate()->first();
                abort_unless((bool) $purchase, 404, 'Direct purchase not found');
                if ($itemsProvided) {
                    $booked = $this->purchaseStock->booked($purchase);
                    $purchase->items()->delete();

                    foreach ($data['items'] as $index => $itemData) {
                        $variantId = $this->resolveVariantId($itemData);

                        DirectPurchaseItem::create([
                            'direct_purchase_id' => $purchase->id,
                            's_no' => $itemData['s_no'] ?: ($index + 1),
                            'product_id' => $itemData['product_id'],
                            'product_name' => $itemData['product_name'],
                            'brand_id' => $itemData['brand_id'],
                            'brand_name' => $itemData['brand_name'],
                            'size' => $itemData['size'],
                            'color_id' => $itemData['color_id'],
                            'color_name' => $itemData['color_name'],
                            'design_no' => $itemData['design_no'],
                            'hsn_code' => $itemData['hsn_code'],
                            'variant_id' => $variantId,
                            'quantity' => $itemData['qty'],
                            'qty' => $itemData['qty'],
                            'cost_price' => $itemData['cost'],
                            'cost' => $itemData['cost'],
                            'entered_cost' => $itemData['entered_cost'] ?? null,
                            'tax_id' => $itemData['tax_id'] ?? null,
                            'tax_amount' => $itemData['tax_amount'] ?? 0,
                            'discount' => $itemData['discount'] ?? 0,
                            'margin_perc' => $itemData['margin_perc'] ?? 0,
                            'price' => $itemData['price'] ?? 0,
                            'amount' => $itemData['amount'] ?? 0,
                            'total_price' => $itemData['amount'] ?? 0,
                            'jump_change_price' => $itemData['jump_change_price'] ?? false,
                            'jump_details' => $itemData['jump_details'] ?? null,
                        ]);

                        $this->propagatePricingToProduct(
                            (int) $itemData['product_id'],
                            (float) $itemData['cost'],
                            (float) $itemData['price'],
                        );
                    }
                    if ($purchase->stock_applied) {
                        $this->purchaseStock->rebook($purchase, $booked, $request->user()?->id);
                    }
                }

                $purchase->update($updates);

                // Labelled and not a Temporary draft: the goods go into stock (once). The barcode screen's
                // Save sends invoice_progress, so this must not wait for invoice_completed.
                $this->purchaseStock->applyIfReady($purchase, $request->user()?->id);

                foreach (array_unique([$previousOrderId, $purchase->purchase_order_id]) as $orderId) {
                    $receipts->sync($orderId);
                }

                return $purchase;
            });
        } catch (InsufficientStockException $e) {
            return response()->json([
                'success' => false,
                'message' => 'This purchase was not changed: some of the goods you took off it are already sold or moved. '.$e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Direct purchase updated successfully',
            'data' => $purchase->fresh(['company', 'supplier', 'transport', 'items.product', 'items.brand', 'items.color'])->loadCount('barcodes'),
        ]);
    }

    public function destroy(int|string $id)
    {
        try {
            DB::transaction(function () use ($id) {
                // Locked first, so a second delete or an edit waits and then sees this one.
                $purchase = DirectPurchase::whereKey($id)->lockForUpdate()->first();
                abort_unless((bool) $purchase, 404, 'Direct purchase not found');
                // Nothing was added to stock for a purchase whose goods were never labelled.
                $this->purchaseStock->takeBack($purchase, request()->user()?->id);

                ChangeLog::keep($purchase);
                $purchase->items()->delete();
                $purchase->delete();
                app(PurchaseOrderReceipts::class)->sync($purchase->purchase_order_id); // Its goods no longer count as received.
            });
        } catch (InsufficientStockException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete this purchase: reversing it would take stock negative (some of it has likely already been sold or moved). '.$e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Direct purchase deleted successfully',
        ]);
    }

    /**
     * A purchase line's cost/price previously only ever landed on
     * direct_purchase_items - a brand-new product (created via the Quick
     * Attribute "+" modal, which only sends code/name) kept
     * products.selling_price at its column default of 0 forever, which is
     * exactly what the POS picker reads. cost_price always reflects the
     * latest purchase; selling_price is only set from a purchase when it's
     * still unset, so a deliberately-chosen merchandising price is never
     * silently overwritten by a later purchase's price.
     */
    private function propagatePricingToProduct(int $productId, float $cost, float $price): void
    {
        $product = Product::find($productId);
        if (! $product) {
            return;
        }

        $updates = [];
        if ($cost > 0) {
            $updates['cost_price'] = $cost;
        }
        if ($price > 0 && (float) $product->selling_price <= 0) {
            $updates['selling_price'] = $price;
        }

        if (! empty($updates)) {
            $product->update($updates);
        }
    }

    /**
     * Uploaded bills (Direct Purchase Search > Upload): the header of each bill, without its items, so no stock moves.
     * A row that cannot be read is left out and named with its row in the sheet.
     */
    public function bulk(Request $request)
    {
        // UploadImportButton posts the plain list of rows; numbers saved offline travel beside them under a text key.
        $rows = array_filter($request->input('rows') ?? $request->all(), fn ($row, $key) => is_int($key) && is_array($row), ARRAY_FILTER_USE_BOTH);
        $storeId = (int) $this->resolveStoreId($request, 1);
        $store = Store::findOrFail($storeId);

        // One query for every supplier in the file, found whatever capitals the file uses.
        $names = collect($rows)->map(fn ($row) => mb_strtolower($this->cell($row, 'supplier_name', 'supplier')))->filter()->unique()->values();
        $suppliers = Supplier::whereIn(DB::raw('LOWER(name)'), $names)->orderByDesc('id')->get()->keyBy(fn (Supplier $supplier) => mb_strtolower($supplier->name));

        [$created, $skipped] = DB::transaction(function () use ($rows, $request, $store, $suppliers) {
            $created = 0;
            $skipped = [];
            foreach ($rows as $index => $row) {
                $bill = $this->importedBill($row, $store);
                if (is_string($bill)) {
                    $skipped[] = ['row' => $index + 2, 'message' => $bill]; // Row 1 of the sheet is the header.

                    continue;
                }
                $name = mb_strtolower($bill['supplier_name']);
                $supplier = $suppliers->get($name);
                if ($supplier && $bill['invoice_no'] !== null && DirectPurchase::where('supplier_id', $supplier->id)->where('invoice_no', $bill['invoice_no'])->whereDate('invoice_date', $bill['invoice_date'])->exists()) {
                    $skipped[] = ['row' => $index + 2, 'message' => "Bill {$bill['invoice_no']} of {$supplier->name} is already entered for this date."];

                    continue;
                }
                if (! $supplier) {
                    $supplier = Supplier::create(['name' => $bill['supplier_name'], 'is_active' => true]);
                    $suppliers->put($name, $supplier);
                }

                $purchaseNo = DocumentNumberService::resolve($request, $store->id, 'PUR');
                DirectPurchase::create([
                    ...$bill,
                    'store_id' => $store->id,
                    'company_id' => $store->id,
                    'company_name' => $store->name,
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'purchase_no' => $purchaseNo,
                    'invoice_no' => $bill['invoice_no'] ?? $purchaseNo,
                    'paid_amount' => 0,
                    'payment_status' => 'UNPAID',
                    'payment_type' => 'CREDIT',
                    'status' => 'COMPLETED',
                    'invoice_workflow_status' => 'invoice_completed',
                    'created_by' => $request->user()->id ?? 1,
                ]);
                $created++;
            }

            return [$created, $skipped];
        });

        return response()->json([
            'success' => true,
            'message' => $created === 1 ? '1 purchase bill added.' : "{$created} purchase bills added.",
            'created' => $created,
            'data' => ['imported' => $created, 'skipped' => $skipped],
        ], $created ? 201 : 200);
    }

    /** The text of the first of these columns that is filled in. */
    private function cell(array $row, string ...$columns): string
    {
        foreach ($columns as $column) {
            $text = is_scalar($row[$column] ?? null) ? trim((string) $row[$column]) : '';
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    /** @return array<string, mixed>|string the bill of one uploaded row, or why it cannot be added */
    private function importedBill(array $row, Store $store): array|string
    {
        $supplier = $this->cell($row, 'supplier_name', 'supplier');
        if ($supplier === '') {
            return 'Fill in the supplier name.';
        }
        // The bills go into the store that is open: a bill marked for another store must not land here.
        $company = $this->cell($row, 'company', 'company_id');
        if ($company !== '' && ! in_array(mb_strtolower($company), [(string) $store->id, mb_strtolower((string) $store->name), mb_strtolower((string) $store->code)], true)) {
            return "This bill is for \"{$company}\", but the open store is {$store->name}. Open that store and upload it there.";
        }

        $amounts = [];
        foreach (['bill_value' => 'Bill value', 'other_charges' => 'Other charges', 'bill_tax' => 'Bill tax', 'pur_discount_perc' => 'Discount %',
            'pur_discount' => 'Discount', 'total' => 'Total', 'bundles' => 'Bundles'] as $column => $label) {
            $typed = $this->cell($row, $column);
            $amounts[$column] = $typed === '' ? null : ImportNumber::from($typed);
            if ($typed !== '' && ($amounts[$column] === null || $amounts[$column] < 0)) {
                return "{$label}: \"{$typed}\" is not an amount.";
            }
        }
        $dates = [];
        foreach (['invoice_date' => 'Invoice date', 'lr_date' => 'LR date'] as $column => $label) {
            $typed = $this->cell($row, $column);
            $dates[$column] = ImportDate::from($typed);
            if ($typed !== '' && $dates[$column] === null) {
                return "{$label}: \"{$typed}\" is not a date. Type it like 31-03-2026.";
            }
        }

        // The total follows the form's rule when the file leaves it blank: value, charges and tax, less the discount.
        $value = $amounts['bill_value'] ?? 0.0;
        $tax = $amounts['bill_tax'] ?? 0.0;
        $discount = $amounts['pur_discount'] ?? round($value * ($amounts['pur_discount_perc'] ?? 0) / 100, 2);
        $total = $amounts['total'] ?? round($value + ($amounts['other_charges'] ?? 0) + $tax - $discount, 2);
        if ($total <= 0) {
            return 'Fill in the bill total.';
        }
        $date = $dates['invoice_date'] ?? BusinessDay::today();

        return [
            'supplier_name' => $supplier,
            'purchase_type' => strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $this->cell($row, 'purchase_type'))) ?: 'textile',
            'po_no' => $this->cell($row, 'po_no') ?: null,
            'transport_name' => $this->cell($row, 'transport_name') ?: null,
            'lr_no' => $this->cell($row, 'lr_no') ?: null,
            'lr_date' => $dates['lr_date'],
            'bundles' => (int) ($amounts['bundles'] ?? 0),
            'retail_location' => $this->cell($row, 'retail_location') ?: null,
            'invoice_no' => $this->cell($row, 'invoice_no') ?: null,
            'invoice_date' => $date,
            'purchase_date' => $date,
            'bill_value' => $value,
            'subtotal' => $value,
            'other_charges' => $amounts['other_charges'] ?? 0,
            'bill_tax' => $tax,
            'tax_amount' => $tax,
            'pur_discount_perc' => $amounts['pur_discount_perc'] ?? ($value > 0 ? round($discount / $value * 100, 2) : 0),
            'pur_discount' => $discount,
            'discount_amount' => $discount,
            'total' => $total,
            'total_amount' => $total,
        ];
    }

    private const PAYMENT_TYPES = ['CREDIT', 'CASH', 'CHEQUE', 'UPI', 'BANK_TRANSFER', 'PART'];

    private const PAYMENT_RULES = [
        'payment_type' => 'required|in:CREDIT,CASH,CHEQUE,UPI,BANK_TRANSFER,PART',
        'credit_days' => 'nullable|integer|min:0|max:365',
    ];

    private const PAYMENT_MESSAGES = [
        'payment_type.in' => 'Choose how the bill is paid: Credit, Cash, Cheque, UPI, Bank transfer or Part paid.',
        'credit_days.max' => 'Credit days can be at most 365.',
        'paid_now.required_if' => 'Enter the amount paid now.',
        'paid_by.required_if' => 'Choose how the part payment was made.',
    ];

    /** @return array{amount: float, mode: string} what is paid on saving: the whole bill, part of it, or nothing on credit */
    private function paymentNow(array $data): array
    {
        return match ($data['payment_type']) {
            'CREDIT' => ['amount' => 0.0, 'mode' => 'CASH'],
            'PART' => ['amount' => round((float) $data['paid_now'], 2), 'mode' => in_array($data['paid_by'], SupplierPaymentWriter::MODES, true) ? $data['paid_by'] : 'CASH'],
            default => ['amount' => round((float) $data['total'], 2), 'mode' => $data['payment_type']],
        };
    }

    /** What is left on credit falls due credit days after the invoice date (today when none). */
    private function dueDate(?string $type, ?int $days, $invoiceDate): ?string
    {
        if (! in_array($type ?: 'CREDIT', ['CREDIT', 'PART'], true) || $days === null) {
            return null;
        }

        return Carbon::parse($invoiceDate ?: now())->addDays($days)->toDateString();
    }

    private function normalizeInput(Request $request): array
    {
        $raw = $request->all();

        $companyId = $raw['companyId'] ?? $raw['company_id'] ?? null;
        $supplierId = $raw['supplierId'] ?? $raw['supplier_id'] ?? null;
        $transportId = $raw['transportId'] ?? $raw['transport_id'] ?? null;

        $items = [];
        $totalQty = 0;
        $rawItems = $raw['items'] ?? [];
        // Each line's purchase tax and HSN default to the product's, so purchase reports by tax and HSN have them.
        $productIds = collect($rawItems)->map(fn ($item) => $item['productId'] ?? $item['product_id'] ?? null)->filter()->unique()->values();
        $productTax = DB::table('products as p')->leftJoin('taxes as t', 't.id', '=', DB::raw('COALESCE(p.purchase_tax_id, p.tax_id)'))
            ->whereIn('p.id', $productIds)->get(['p.id', 'p.hsn_code', 't.id as tax_id', 't.rate'])->keyBy('id');

        foreach ($rawItems as $item) {
            $productId = $item['productId'] ?? $item['product_id'] ?? null;
            $qty = (float) ($item['qty'] ?? $item['quantity'] ?? 1);
            $cost = (float) ($item['cost'] ?? $item['cost_price'] ?? 0);
            $marginPerc = (float) ($item['marginPerc'] ?? $item['margin_perc'] ?? 0);
            $price = (float) ($item['price'] ?? 0);
            $amount = (float) ($item['amount'] ?? ($qty * $cost));
            $product = $productTax->get($productId);
            $taxPerc = (float) ($item['purchaseTaxPerc'] ?? $item['purchase_tax_perc'] ?? $product?->rate ?? 0);
            $lineTax = $item['taxAmount'] ?? $item['tax_amount'] ?? null;
            // The cost typed with the tax in it: the line's tax is taken out of what was typed, and `cost` is without it.
            $enteredCost = (float) ($item['enteredCost'] ?? $item['entered_cost'] ?? 0);
            if ($enteredCost > 0) {
                $cost = LineTax::split(round($enteredCost, 2), $taxPerc, true)['net'];
                $lineTax = LineTax::split(max(0, round($qty * $enteredCost - (float) ($item['discount'] ?? 0), 2)), $taxPerc, true)['tax'];
            } elseif ($lineTax === null || (float) $lineTax == 0.0) {
                // The supplier charges tax on the cost: each size row at its own rate, else cost x qty less discount.
                $details = is_array($item['jumpDetails'] ?? null) ? $item['jumpDetails'] : [];
                $lineTax = $details
                    ? collect($details)->sum(fn ($d) => (float) ($d['cost'] ?? $cost) * (float) ($d['qty'] ?? 0) * (float) ($d['purchaseTaxPerc'] ?? $taxPerc) / 100)
                    : max(0, $qty * $cost - (float) ($item['discount'] ?? 0)) * $taxPerc / 100;
            }

            $totalQty += $qty;

            $items[] = [
                's_no' => $item['sNo'] ?? $item['s_no'] ?? 1,
                'product_id' => $productId,
                'product_name' => $item['productName'] ?? $item['product_name'] ?? null,
                'brand_id' => $item['brandId'] ?? $item['brand_id'] ?? null,
                'brand_name' => $item['brandName'] ?? $item['brand_name'] ?? null,
                'size' => $item['size'] ?? null,
                'color_id' => $item['colorId'] ?? $item['color_id'] ?? null,
                'color_name' => $item['colorName'] ?? $item['color_name'] ?? null,
                'design_no' => $item['designNo'] ?? $item['design_no'] ?? null,
                'hsn_code' => ($item['hsnCode'] ?? $item['hsn_code'] ?? null) ?: $product?->hsn_code,
                'tax_id' => $item['taxId'] ?? $item['tax_id'] ?? $product?->tax_id,
                'qty' => $qty,
                'cost' => $cost,
                'entered_cost' => $enteredCost > 0 ? $enteredCost : null,
                'discount' => (float) ($item['discount'] ?? 0),
                'margin_perc' => $marginPerc,
                'price' => $price,
                'amount' => $amount,
                'tax_amount' => round((float) $lineTax, 2),
                'jump_change_price' => (bool) ($item['jumpChangePrice'] ?? $item['jump_change_price'] ?? false),
                'jump_details' => $item['jumpDetails'] ?? $item['jump_details'] ?? null,
            ];
        }

        return [
            'company_id' => $companyId,
            'company_name' => $raw['companyName'] ?? $raw['company_name'] ?? null,
            'supplier_id' => $supplierId,
            'supplier_name' => $raw['supplierName'] ?? $raw['supplier_name'] ?? null,
            'purchase_type' => $raw['purchaseType'] ?? $raw['purchase_type'] ?? 'textile',
            'po_no' => $raw['poNo'] ?? $raw['po_no'] ?? null,
            'purchase_order_id' => $raw['purchaseOrderId'] ?? $raw['purchase_order_id'] ?? null,
            'transport_id' => $transportId,
            'transport_name' => $raw['transportName'] ?? $raw['transport_name'] ?? null,
            'lr_no' => $raw['lrNo'] ?? $raw['lr_no'] ?? null,
            'lr_date' => $raw['lrDate'] ?? $raw['lr_date'] ?? null,
            'bundles' => (int) ($raw['bundles'] ?? 0),
            'retail_location' => $raw['retailLocation'] ?? $raw['retail_location'] ?? null,
            'invoice_no' => $raw['invoiceNo'] ?? $raw['invoice_no'] ?? null,
            'invoice_date' => $raw['invoiceDate'] ?? $raw['invoice_date'] ?? null,
            'igst' => (bool) ($raw['igst'] ?? false),
            'i_discount' => (bool) ($raw['iDiscount'] ?? $raw['i_discount'] ?? false),
            'tax_type_id' => $raw['taxTypeId'] ?? $raw['tax_type_id'] ?? null,
            'tax_type_name' => $raw['taxTypeName'] ?? $raw['tax_type_name'] ?? null,
            'tax_value' => (float) ($raw['taxValue'] ?? $raw['tax_value'] ?? 0),
            'tax_discount' => (float) ($raw['taxDiscount'] ?? $raw['tax_discount'] ?? 0),
            'tax_amount' => (float) ($raw['taxAmount'] ?? $raw['tax_amount'] ?? 0),
            'tax_lines' => $raw['taxLines'] ?? $raw['tax_lines'] ?? [],
            'bill_value' => (float) ($raw['billValue'] ?? $raw['bill_value'] ?? 0),
            'other_charges' => (float) ($raw['otherCharges'] ?? $raw['other_charges'] ?? 0),
            'bill_tax' => (float) ($raw['billTax'] ?? $raw['bill_tax'] ?? 0),
            'pur_discount_perc' => (float) ($raw['purDiscountPerc'] ?? $raw['pur_discount_perc'] ?? 0),
            'pur_discount' => (float) ($raw['purDiscount'] ?? $raw['pur_discount'] ?? 0),
            'total' => (float) ($raw['total'] ?? 0),
            'invoice_workflow_status' => $raw['invoiceWorkflowStatus'] ?? $raw['invoice_workflow_status'] ?? 'invoice_completed',
            'payment_type' => strtoupper((string) (($raw['paymentType'] ?? $raw['payment_type'] ?? null) ?: 'CREDIT')),
            'credit_days' => ($days = $raw['creditDays'] ?? $raw['credit_days'] ?? null) === null || $days === '' ? null : (int) $days,
            'paid_now' => (float) ($raw['paidNow'] ?? $raw['paid_now'] ?? 0),
            'paid_by' => strtoupper((string) (($raw['paidBy'] ?? $raw['paid_by'] ?? null) ?: 'CASH')),
            'cheque_no' => trim((string) ($raw['chequeNo'] ?? $raw['cheque_no'] ?? '')) ?: null,
            'cheque_date' => ($raw['chequeDate'] ?? $raw['cheque_date'] ?? null) ?: null,
            'total_qty' => $totalQty,
            'items' => $items,
        ];
    }
}
