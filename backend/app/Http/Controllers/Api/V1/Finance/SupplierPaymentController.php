<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\StoreSupplierPaymentRequest;
use App\Models\DirectPurchase;
use App\Models\OpeningBill;
use App\Models\PurchaseInvoice;
use App\Models\StockBatch;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SystemConfiguration;
use App\Services\Accounting\SupplierDues;
use App\Services\Accounting\SupplierPaymentWriter;
use App\Services\Inventory\DirectPurchaseStock;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class SupplierPaymentController extends Controller
{
    public function __construct(
        protected PaginationService $paginationService
    ) {}

    public function dashboardSummary(Request $request)
    {
        $storeId = $this->resolveStoreId($request, null);
        // Global store scopes still restrict an aggregate view to the caller's stores.
        $payments = SupplierPayment::query()
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            // Before the 1st of next month, not BETWEEN ... '-31': a date stored with a time misses the last day.
            ->where('payment_date', '>=', now()->startOfMonth()->toDateString())->where('payment_date', '<', now()->addMonthNoOverflow()->startOfMonth()->toDateString())
            ->selectRaw('COUNT(*) as payment_count, COALESCE(SUM(amount), 0) as total_paid')->toBase()->first();

        $dues = app(SupplierDues::class)->open($storeId ? (int) $storeId : null);

        return response()->json([
            'success' => true,
            'data' => [
                'totalPaymentsThisMonth' => (int) $payments->payment_count,
                'totalAmountPaidThisMonth' => (float) $payments->total_paid,
                'pendingPayments' => $dues->count(),
                'totalPayables' => round($dues->sum('balance'), 2),
                'paidThisMonth' => (float) $payments->total_paid,
                'overduePayables' => round($dues->filter(fn ($bill) => SupplierDues::overdue($bill->due_date, $bill->bill_date))->sum('balance'), 2),
                'totalSuppliers' => Supplier::count(),
            ],
        ]);
    }

    public function index(Request $request)
    {
        $storeId = $request->header('X-Company-Scope-Id');
        $query = SupplierPayment::with(['supplier', 'store', 'creator'])
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('store_id', $storeId));

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('payment_no', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($sq) use ($search) {
                        $sq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->boolean('all') || $request->input('limit') == 500 || $request->input('limit') == 1000) {
            [$items, $whole] = WholeList::read($query, $request, ['payment_date' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $items,
                ...$whole,
            ]);
        }

        $paginated = $this->paginationService->paginate($query, 'supplier_payments', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'allowed_sorts' => ['id', 'payment_date', 'payment_no', 'amount', 'created_at'],
        ]);

        return response()->json($paginated);
    }

    public function store(StoreSupplierPaymentRequest $request)
    {
        $storeId = $this->resolveStoreId($request, 1);

        $payment = app(SupplierPaymentWriter::class)->save($request, (int) $storeId, $request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Supplier payment '.$payment->payment_no.' saved.',
            'data' => $payment->load('supplier'),
        ], 201);
    }

    public function pending(Request $request)
    {
        $storeId = $this->resolveStoreId($request, null);
        $search = trim((string) $request->input('search', ''));
        // One supplier's bills (the dashboard's Supplier Payments rows link here).
        $supplierId = $request->integer('supplier_id') ?: null;

        $dues = app(SupplierDues::class)->open($storeId ? (int) $storeId : null, $supplierId, $search);
        // The page's filters: store, bill date and the supplier's city (kept on a supplier as the city's id or its name).
        $company = $request->integer('company_id');
        [$from, $to] = [$request->input('from_date'), $request->input('to_date')];
        $cityId = $request->integer('city_id');
        $city = $cityId ? array_filter([(string) $cityId, mb_strtolower((string) SystemConfiguration::whereKey($cityId)->get()->map(fn ($row) => $row->value ?? $row->config_value)->first())]) : [];
        $dues = $dues->when($company, fn ($rows) => $rows->where('store_id', $company))->when($from, fn ($rows) => $rows->where('date', '>=', $from))
            ->when($to, fn ($rows) => $rows->filter(fn ($bill) => $bill->date && $bill->date <= $to))
            ->when($city, fn ($rows) => $rows->filter(fn ($bill) => in_array(mb_strtolower(trim((string) $bill->city)), $city, true)))->values();
        $rows = $dues->map(fn (object $bill) => [
            'id' => (int) $bill->id,
            'invoice_type' => $bill->type,
            'invoice_no' => $bill->no,
            'supplier_name' => $bill->supplier_name ?? 'Unknown Supplier',
            'supplier_id' => $bill->supplier_id === null ? null : (int) $bill->supplier_id,
            'invoice_date' => $bill->date,
            'due_date' => $bill->due_date,
            'overdue' => SupplierDues::overdue($bill->due_date, $bill->bill_date),
            'total_amount' => (float) $bill->total,
            'paid_amount' => (float) $bill->paid,
            'returned_amount' => $bill->returned,
            'balance_due' => $bill->balance,
            'days' => $bill->date ? (int) now()->diffInDays($bill->date, true) : 0,
            'discount_perc' => (float) ($bill->discount && $bill->total > 0 ? round($bill->discount / $bill->total * 100, 1) : 0),
            'total' => (float) $bill->total,
            'paid' => (float) $bill->paid,
            'balance' => $bill->balance,
            'amount' => (float) $bill->total,
        ])->all();

        // No source is capped: this list adds up to what the shop owes, so every open bill is read and the pages are cut here.
        $total = count($rows);
        $totalPayable = array_sum(array_column($rows, 'balance_due'));
        // The dues report and exports ask for all=true: every row, not the first page.
        $limit = $request->boolean('all') ? max(1, $total) : max(1, (int) $request->input('limit', 20));
        $page = $request->boolean('all') ? 1 : max(1, (int) $request->input('page', 1));
        $totalPages = max((int) ceil($total / $limit), 1);
        $pagedRows = array_slice($rows, ($page - 1) * $limit, $limit);

        return response()->json([
            'success' => true,
            'data' => $pagedRows,
            'total' => $total,
            'totalPayable' => $totalPayable,
            'pagination' => [
                'total' => $total,
                'totalPages' => $totalPages,
            ],
        ]);
    }

    public function history(Request $request)
    {
        return $this->index($request);
    }

    /**
     * Invoice-level detail for the "click an invoice number" drill-down.
     * The frontend (SupplierPayment.jsx) has always expected an
     * {invoice, lines, summary} shape - the previous version of this
     * method returned the raw Eloquent model instead, so this screen never
     * actually rendered real data. Also adds invoice-level batch tracking:
     * sold/remaining quantity and value per line, sourced from the same
     * stock_batches ledger StockService writes on every purchase/sale -
     * never derived from current product-level stock, and never merged
     * across suppliers/invoices (each batch is scoped to exactly one
     * reference_type + reference_id).
     */
    public function pendingDetails(Request $request, $type, int|string $id)
    {
        if ($type === 'invoice') {
            $inv = PurchaseInvoice::with(['supplier', 'items.product', 'items.variant.brand', 'items.variant.size'])->find($id);
            if (! $inv) {
                return response()->json(['success' => false, 'message' => 'Purchase invoice not found'], 404);
            }

            $sellThrough = StockBatch::sellThroughByVariant('PURCHASE_INVOICE', $inv->id, $inv->items->pluck('variant_id'));

            $lines = $inv->items->map(function ($item) use ($sellThrough) {
                return $this->buildLine(
                    id: $item->id,
                    productName: $item->product?->name,
                    brandName: $item->variant?->brand->name ?? $item->product?->brand?->name,
                    size: $item->variant?->size?->name,
                    designNo: $item->variant?->design_no,
                    rate: (float) $item->rate,
                    purchasedQty: (float) $item->quantity,
                    variantId: $item->variant_id,
                    sellThrough: $sellThrough,
                );
            })->values();

            $paid = (float) $inv->paid_amount;
            $total = (float) $inv->grand_total;
            $returned = $this->returnedOn('invoice', $inv, $inv->supplier_id);

            return response()->json(['success' => true, 'data' => [
                'invoice' => [
                    'id' => $inv->id,
                    'invoice_type' => 'invoice',
                    'invoice_no' => $inv->invoice_no,
                    'supplier_id' => $inv->supplier_id,
                    'supplier_name' => $inv->supplier?->name,
                    'company_name' => null,
                    'invoice_date' => $inv->invoice_date ? Carbon::parse($inv->invoice_date)->toDateString() : null,
                    'total' => $total,
                    'tax' => (float) $inv->tax_amount,
                    'discount' => (float) $inv->discount_amount,
                    'paid' => $paid,
                    'returned' => $returned,
                    'balance' => max(0, round($total - $paid - $returned, 2)),
                    'payment_amount' => $total,
                    'paid_amount' => $paid,
                    'outstanding_amount' => max(0, round($total - $paid - $returned, 2)),
                ],
                'lines' => $lines,
                'summary' => $this->buildSummary($lines),
            ]]);
        }

        if ($type === 'opening') {
            // An opening bill has no items; it is just what was owed when the books started.
            $bill = OpeningBill::where('party_type', 'supplier')->find($id);
            if (! $bill) {
                return response()->json(['success' => false, 'message' => 'Opening bill not found'], 404);
            }
            $total = (float) $bill->amount;
            $paid = (float) $bill->paid_amount;
            $returned = $this->returnedOn('opening', $bill, $bill->party_id);

            return response()->json(['success' => true, 'data' => [
                'invoice' => [
                    'id' => $bill->id, 'invoice_type' => 'opening', 'invoice_no' => $bill->bill_no,
                    'supplier_id' => (int) $bill->party_id, 'supplier_name' => Supplier::whereKey($bill->party_id)->value('name'), 'company_name' => null,
                    'invoice_date' => $bill->bill_date?->toDateString(), 'total' => $total, 'tax' => 0.0, 'discount' => 0.0,
                    'paid' => $paid, 'returned' => $returned, 'balance' => max(0, round($total - $paid - $returned, 2)), 'payment_amount' => $total, 'paid_amount' => $paid,
                    'outstanding_amount' => max(0, round($total - $paid - $returned, 2)),
                ],
                'lines' => [],
                'summary' => $this->buildSummary(collect()),
            ]]);
        }

        $dir = DirectPurchase::with(['supplier', 'items.product'])->find($id);
        if (! $dir) {
            return response()->json(['success' => false, 'message' => 'Direct purchase not found'], 404);
        }

        $sellThrough = app(DirectPurchaseStock::class)->sellThrough($dir);

        $lines = $dir->items->map(function ($item) use ($sellThrough) {
            return $this->buildLine(
                id: $item->id,
                productName: $item->product_name ?? $item->product?->name,
                brandName: $item->brand_name,
                size: $item->size,
                designNo: $item->design_no,
                rate: (float) $item->cost,
                purchasedQty: (float) $item->qty,
                variantId: $item->variant_id,
                sellThrough: $sellThrough,
            );
        })->values();

        $paid = (float) $dir->paid_amount;
        $total = (float) $dir->total_amount;
        $returned = $this->returnedOn('direct', $dir, $dir->supplier_id);

        return response()->json(['success' => true, 'data' => [
            'invoice' => [
                'id' => $dir->id,
                'invoice_type' => 'direct',
                'invoice_no' => $dir->invoice_no ?: $dir->purchase_no,
                'supplier_id' => $dir->supplier_id,
                'supplier_name' => $dir->supplier->name ?? $dir->supplier_name,
                'company_name' => $dir->company_name,
                'invoice_date' => $dir->invoice_date ?: $dir->purchase_date,
                'total' => $total,
                'tax' => (float) $dir->tax_amount,
                'discount' => (float) $dir->discount_amount,
                'paid' => $paid,
                'returned' => $returned,
                'balance' => max(0, round($total - $paid - $returned, 2)),
                'payment_amount' => $total,
                'paid_amount' => $paid,
                'outstanding_amount' => max(0, round($total - $paid - $returned, 2)),
            ],
            'lines' => $lines,
            'summary' => $this->buildSummary($lines),
        ]]);
    }

    /** What goods sent back took off this bill (SupplierDues). */
    private function returnedOn(string $type, Model $bill, int|string|null $supplierId): float
    {
        return $supplierId ? app(SupplierDues::class)->returned((int) $bill->store_id, (int) $supplierId)["$type:{$bill->id}"] ?? 0.0 : 0.0;
    }

    private function buildLine(
        $id,
        ?string $productName,
        ?string $brandName,
        ?string $size,
        ?string $designNo,
        float $rate,
        float $purchasedQty,
        ?int $variantId,
        Collection $sellThrough,
    ): array {
        $through = $variantId ? $sellThrough->get($variantId) : null;
        $soldQty = $through['sold_qty'] ?? null;
        $remainingQty = $through['remaining_qty'] ?? null;
        $earliestReceivedAt = $through['earliest_received_at'] ?? null;

        $daysInStock = $earliestReceivedAt ? max(1, (int) now()->diffInDays($earliestReceivedAt, true)) : null;
        $velocity = ($soldQty !== null && $daysInStock !== null) ? round($soldQty / $daysInStock, 3) : null;
        $movementStatus = $velocity !== null ? $this->classifyMovement($velocity) : null;

        return [
            'id' => $id,
            'product_name' => $productName,
            'brand_name' => $brandName,
            'size' => $size,
            'design_no' => $designNo,
            'rate' => $rate,
            'purchased_qty' => $purchasedQty,
            'purchase_cost' => $rate,
            'purchased_value' => $purchasedQty * $rate,
            'sold_qty' => $soldQty,
            'remaining_qty' => $remainingQty,
            'remaining_stock_value' => $remainingQty !== null ? $remainingQty * $rate : null,
            'days_in_stock' => $daysInStock,
            'velocity' => $velocity,
            'movement_status' => $movementStatus,
        ];
    }

    /** Sales velocity (units sold per day since the stock was received) tiering. */
    private function classifyMovement(float $velocity): string
    {
        if ($velocity >= 1) {
            return 'FAST';
        }
        if ($velocity < 0.3) {
            return 'SLOW';
        }

        return 'MODERATE';
    }

    /**
     * Movement relaxes the sold% bar for "eligible for payment": a Fast
     * Moving item will clear its remaining stock soon even if not fully
     * sold yet, so it needs a lower sold% to be considered safe to pay;
     * a Slow Moving item needs much more of it actually sold first.
     */
    private function eligibilityThreshold(?string $movementStatus): float
    {
        return match ($movementStatus) {
            'FAST' => 0.30,
            'SLOW' => 0.70,
            default => 0.50,
        };
    }

    private function buildSummary($lines): array
    {
        $purchasedQty = (float) $lines->sum('purchased_qty');
        $soldQty = (float) $lines->sum('sold_qty');
        $remainingQty = $lines->sum('remaining_qty');
        $purchasedValue = (float) $lines->sum('purchased_value');
        $remainingStockValue = $lines->sum('remaining_stock_value');

        // Dominant movement tier = whichever tier's lines carry the most
        // purchased qty, so one odd line doesn't skew the whole invoice's
        // verdict. Falls back to null (no batch/sell-through data yet -
        // e.g. a purchase not yet Completed) rather than guessing.
        $tieredQty = $lines->filter(fn ($l) => $l['movement_status'])->groupBy('movement_status')
            ->map(fn ($group) => $group->sum('purchased_qty'));
        $movementStatus = $tieredQty->isEmpty() ? null : $tieredQty->sortDesc()->keys()->first();

        $soldPct = $purchasedQty > 0 ? $soldQty / $purchasedQty : 0;
        $threshold = $this->eligibilityThreshold($movementStatus);
        $eligible = $movementStatus !== null && $soldPct >= $threshold;

        $movementLabel = match ($movementStatus) {
            'FAST' => 'Fast Moving',
            'SLOW' => 'Slow Moving',
            'MODERATE' => 'Moderate Moving',
            default => 'No Sales Data',
        };
        $pctLabel = round($soldPct * 100).'%';
        $reason = $movementStatus === null
            ? 'No stock movement recorded yet for this invoice.'
            : ($eligible
                ? "{$pctLabel} sold, {$movementLabel} - eligible for payment."
                : "{$pctLabel} sold, {$movementLabel} - needs ".round($threshold * 100).'%+ sold before payment is recommended.');

        return [
            'purchased_qty' => $purchasedQty,
            'sold_qty' => $soldQty,
            'remaining_qty' => $remainingQty,
            'purchased_value' => $purchasedValue,
            'remaining_stock_value' => $remainingStockValue,
            'movement_status' => $movementStatus,
            'movement_label' => $movementLabel,
            'eligible_for_payment' => $eligible,
            'eligibility_reason' => $reason,
        ];
    }
}
