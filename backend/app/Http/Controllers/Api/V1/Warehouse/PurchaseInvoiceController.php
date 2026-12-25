<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\Supplier;
use App\Services\Documents\DocumentNumberService;
use App\Services\Forms\WarehouseInvoiceForm;
use App\Services\Inventory\StockService;
use App\Services\Inventory\VariantResolverService;
use App\Services\Settings\ChangeLog;
use App\Support\GroupAggregationService;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PurchaseInvoiceController extends Controller
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly VariantResolverService $variantResolver,
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    private function filteredQuery(Request $request)
    {
        $query = PurchaseInvoice::with(['supplier', 'items.product', 'transport', 'company:id,name']);

        // This never scoped by store at all - every store's invoices were
        // returned regardless of X-Company-Scope-Id, unlike every sibling
        // purchase-list endpoint (DirectPurchaseController etc.) which does.
        $storeId = $request->header('X-Company-Scope-Id');
        if ($storeId && $storeId !== 'all') {
            $query->where('store_id', $storeId);
        }

        if ($request->filled('from') && $request->filled('to')) {
            $query->whereBetween('invoice_date', [
                Carbon::parse($request->input('from'))->startOfDay(),
                Carbon::parse($request->input('to'))->endOfDay(),
            ]);
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('invoice_no', 'like', "%{$search}%")
                    ->orWhere('supplier_invoice_no', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($sq) use ($search) {
                        $sq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        // The supplier's own page (mobile): only this supplier's invoices.
        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', (int) $request->input('supplier_id'));
        }
        if ($request->filled('transport_entry_id')) {
            $query->where('transport_entry_id', (int) $request->input('transport_entry_id'));
        }

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        // index() below paginates against 'purchase_invoices', not the 'invoices' key already in
        // config/pagination.php (that one is unused by this controller) -- matched here so
        // groupable_columns actually applies.
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'purchase_invoices', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        if ($request->boolean('all') || $request->input('limit') == 500 || $request->input('limit') == 1000) {
            [$items, $whole] = WholeList::read($query, $request, ['invoice_date' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $items,
                ...$whole,
            ]);
        }

        $paginated = $this->paginationService->paginate($query, 'purchase_invoices', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'allowed_sorts' => ['id', 'invoice_date', 'invoice_no', 'created_at'],
        ]);

        return response()->json($paginated);
    }

    public function store(Request $request)
    {
        $warehouseHeader = ($request->has('transportEntryId') || $request->has('transport_entry_id'))
            && collect($request->input('items', []))->every(fn ($row) => empty($row['product_id']) && empty($row['productId']));
        if ($warehouseHeader) {
            $invoice = app(WarehouseInvoiceForm::class)->save($request, (int) $this->resolveStoreId($request, 1));

            return response()->json(['success' => true, 'message' => 'Invoice saved successfully', 'data' => $invoice], 201);
        }
        $validator = Validator::make($request->all(), [
            'supplier_id' => 'nullable|exists:suppliers,id',
            'invoice_date' => 'nullable|date',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.rate' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $storeId = $this->resolveStoreId($request, 1);

        $invoice = DB::transaction(function () use ($request, $storeId) {
            $supplierId = $request->input('supplier_id');
            if (! $supplierId) {
                $defaultSupplier = Supplier::first();
                $supplierId = $defaultSupplier ? $defaultSupplier->id : 1;
            }

            $invoiceNo = $request->input('invoice_no') ?: DocumentNumberService::resolve($request, (int) $storeId, 'PINV');

            $subtotal = 0;
            $taxAmount = 0;
            $itemsData = $request->input('items', []);

            foreach ($itemsData as $item) {
                $qty = (float) ($item['quantity'] ?? 1);
                $rate = (float) ($item['rate'] ?? $item['unit_price'] ?? 0);
                $itemTax = (float) ($item['tax_amount'] ?? 0);
                $subtotal += ($qty * $rate);
                $taxAmount += $itemTax;
            }

            $grandTotal = $subtotal + $taxAmount;

            $purchaseInvoice = PurchaseInvoice::create([
                'store_id' => $storeId,
                'supplier_id' => $supplierId,
                'invoice_no' => $invoiceNo,
                'invoice_date' => $request->input('invoice_date') ?: now()->toDateString(),
                'supplier_invoice_no' => $request->input('supplier_invoice_no'),
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'grand_total' => $grandTotal,
                'status' => $request->input('status', 'APPROVED'),
                'notes' => $request->input('notes'),
                'created_by' => $request->user()->id ?? 1,
            ]);

            foreach ($itemsData as $item) {
                $qty = (float) ($item['quantity'] ?? 1);
                $rate = (float) ($item['rate'] ?? $item['unit_price'] ?? 0);
                $total = ($qty * $rate) + (float) ($item['tax_amount'] ?? 0);
                $variantId = $this->variantResolver->resolveFromItemArray($item, (int) $item['product_id']);

                PurchaseInvoiceItem::create([
                    'purchase_invoice_id' => $purchaseInvoice->id,
                    'product_id' => $item['product_id'],
                    'variant_id' => $variantId,
                    'quantity' => $qty,
                    'rate' => $rate,
                    'tax_id' => $item['tax_id'] ?? null,
                    'tax_amount' => $item['tax_amount'] ?? 0,
                    'discount' => $item['discount'] ?? 0,
                    'total' => $total,
                ]);

                $this->stockService->adjust(
                    storeId: (int) $storeId,
                    productId: (int) $item['product_id'],
                    variantId: $variantId,
                    delta: $qty,
                    referenceType: 'PURCHASE_INVOICE',
                    referenceId: $purchaseInvoice->id,
                    costPrice: $rate,
                    userId: $request->user()?->id,
                );
            }

            return $purchaseInvoice;
        });

        return response()->json([
            'success' => true,
            'message' => 'Purchase invoice created successfully',
            'data' => $invoice->load(['supplier', 'items.product']),
        ], 201);
    }

    public function show(int|string $id)
    {
        $invoice = PurchaseInvoice::with(['supplier', 'items.product', 'transport', 'company:id,name'])->find($id);

        if (! $invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase invoice not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $invoice,
        ]);
    }

    public function update(Request $request, int|string $id)
    {
        $invoice = PurchaseInvoice::find($id);

        if (! $invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase invoice not found',
            ], 404);
        }

        if (($invoice->master_details['workflow'] ?? null) === 'warehouse_invoice') {
            $invoice = ChangeLog::edit($invoice, fn () => app(WarehouseInvoiceForm::class)->save($request, (int) $invoice->store_id, $invoice));

            return response()->json(['success' => true, 'message' => 'Invoice updated successfully', 'data' => $invoice]);
        }

        ChangeLog::edit($invoice, fn () => $invoice->update($request->only([
            'supplier_id', 'invoice_date', 'supplier_invoice_no', 'status', 'notes',
        ])));

        return response()->json([
            'success' => true,
            'message' => 'Purchase invoice updated successfully',
            'data' => $invoice->load(['supplier', 'items.product']),
        ]);
    }

    public function destroy(int|string $id)
    {
        try {
            DB::transaction(function () use ($id) {
                // Locked first, so a second delete waits and then finds nothing left to take out of stock.
                $invoice = PurchaseInvoice::whereKey($id)->lockForUpdate()->first();
                abort_unless((bool) $invoice, 404, 'Purchase invoice not found');
                foreach ($invoice->items as $item) {
                    $this->stockService->adjust(
                        storeId: (int) $invoice->store_id,
                        productId: (int) $item->product_id,
                        variantId: $item->variant_id ? (int) $item->variant_id : null,
                        delta: -(float) $item->quantity,
                        referenceType: 'PURCHASE_INVOICE',
                        referenceId: $invoice->id,
                        costPrice: (float) $item->rate,
                    );
                }

                ChangeLog::keep($invoice);
                $invoice->items()->delete();
                $invoice->delete();
            });
        } catch (InsufficientStockException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete this invoice: reversing it would take stock negative (some of it has likely already been sold or moved). '.$e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Purchase invoice deleted successfully',
        ]);
    }
}
