<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use App\Models\Barcode;
use App\Models\Customer;
use App\Models\DealerInvoice;
use App\Models\DealerInvoiceItem;
use App\Models\DealerInvoicePayment;
use App\Models\DealerInvoiceReturn;
use App\Models\DealerInvoiceReturnItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tax;
use App\Services\Approvals\ApprovalService;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockRules;
use App\Services\Inventory\StockService;
use App\Services\Sales\DealerBalances;
use App\Support\ConfigurationNames;
use App\Support\CostFields;
use App\Support\GroupAggregationService;
use App\Support\PaginationService;
use App\Support\Sales\LineTax;
use App\Support\WholeList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dealer (wholesale) invoices and returns. An invoice takes its goods out of stock and posts a credit sale;
 * a return brings goods back in and reverses the sale (LedgerPoster dealer_return); cancelling an invoice
 * puts its stock back and drops its voucher. Totals are recomputed here, never taken from the screen.
 */
class DealerInvoiceController extends Controller
{
    public function __construct(
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
        private readonly StockService $stockService,
    ) {}

    /** Every reply of these pages: without cost and margin when the role may not see them. */
    public function callAction(string $method, array $parameters): mixed
    {
        return CostFields::hide($this->{$method}(...array_values($parameters)), request()->user());
    }

    private function filteredQuery(Request $request)
    {
        $storeId = $request->header('X-Company-Scope-Id');
        $query = DealerInvoice::with(['customer', 'items.product', 'creator:id,name', 'payments'])
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('store_id', $storeId));

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('invoice_no', 'like', "%{$search}%")
                    ->orWhere(fn ($n) => DocumentNumberService::whereNumber($n, 'invoice_no', (string) $search, 'D'))
                    ->orWhere('so_no', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%");
                    });
            });
        }
        // The Dealer Invoice Return page: this dealer's invoices that goods can still come back from.
        $query->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', (int) $request->input('customer_id')))
            ->when($request->boolean('returnable'), fn ($q) => $q->whereNotIn('status', DealerBalances::CANCELLED));

        return $query;
    }

    private function filteredReturnQuery(Request $request)
    {
        $storeId = $request->header('X-Company-Scope-Id');
        $query = DealerInvoiceReturn::with(['customer', 'items.product', 'creator:id,name', 'dealerInvoice:id,invoice_no'])
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('store_id', $storeId));

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('return_no', 'like', "%{$search}%")
                    ->orWhere(fn ($n) => DocumentNumberService::whereNumber($n, 'return_no', (string) $search, 'DR'))
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
            });
        }

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'dealer_invoices', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function returnsGroupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredReturnQuery($request), 'dealer_invoice_returns', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        return $this->listing($request, $this->filteredQuery($request), 'dealer_invoices', 'invoice_date', 'invoice_no');
    }

    public function returnsIndex(Request $request)
    {
        return $this->listing($request, $this->filteredReturnQuery($request), 'dealer_invoice_returns', 'return_date', 'return_no');
    }

    private function listing(Request $request, $query, string $resource, string $dateColumn, string $numberColumn): JsonResponse
    {
        if ($request->boolean('all') || $request->input('limit') == 500 || $request->input('limit') == 1000) {
            [$items, $whole] = WholeList::read($query, $request, [$dateColumn => 'desc']);

            $balances = $resource === 'dealer_invoices' ? app(DealerBalances::class)->forInvoices($items->pluck('id')->all()) : [];

            return response()->json(['success' => true, 'data' => $items->map(fn ($doc) => $this->present($doc, $balances[$doc->id] ?? null)), ...$whole]);
        }

        $result = $this->paginationService->paginate($query, $resource, $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', $dateColumn, $numberColumn, 'created_at'],
        ]);
        $balances = $resource === 'dealer_invoices' ? app(DealerBalances::class)->forInvoices(collect($result['data'])->pluck('id')->all()) : [];
        $result['data'] = collect($result['data'])->map(fn ($doc) => $this->present($doc, $balances[$doc->id] ?? null))->all();

        return response()->json($result);
    }

    /** The list and detail shape both dealer screens read (bill_no/return_no, dates, customer, products, qty, amount). */
    private function present(DealerInvoice|DealerInvoiceReturn $doc, ?array $balance = null): array
    {
        $isReturn = $doc instanceof DealerInvoiceReturn;
        if (! $isReturn) {
            $balance ??= app(DealerBalances::class)->forInvoices([$doc->id])[$doc->id] ?? null;
        }
        $date = $isReturn ? $doc->return_date : $doc->invoice_date;
        $stamp = $date->toDateString().' '.($doc->created_at?->format('H:i:s') ?? '00:00:00');

        return array_merge($doc->toArray(), [
            // Shown short, like POS bills (D261116-0001); invoice_no / return_no keep the full stored number.
            $isReturn ? 'return_no' : 'bill_no' => $isReturn ? DocumentNumberService::short($doc->return_no, 'DR') : DocumentNumberService::short($doc->invoice_no, 'D'),
            $isReturn ? 'return_at' : 'sale_at' => $stamp,
            'customer_name' => $doc->customer?->name,
            'customer_gstin' => $doc->customer?->gstin,
            'total_qty' => (float) $doc->items->sum('quantity'),
            'amount' => (float) $doc->grand_total,
            // hsn_code feeds the B2B tax and HSN reports; the line's tax rate is not stored, the reports derive it from the amounts.
            'items' => $doc->items->map(fn ($item) => array_merge($item->toArray(), ['product_name' => $item->product?->name, 'hsn_code' => $item->product?->hsn_code]))->all(),
        ], $isReturn ? [
            'dealer_invoice' => $doc->dealerInvoice ? ['id' => $doc->dealerInvoice->id, 'invoice_no' => $doc->dealerInvoice->invoice_no,
                'bill_no' => DocumentNumberService::short($doc->dealerInvoice->invoice_no, 'D')] : null,
        ] : [
            'paid_now' => $balance['paid_now'] ?? 0, 'received' => $balance['received'] ?? 0, 'returned' => $balance['returned'] ?? 0, 'credit_used' => $balance['credit_used'] ?? 0,
            'paid_amount' => round(($balance['paid_now'] ?? 0) + ($balance['received'] ?? 0), 2),
            'balance' => $balance['balance'] ?? (float) $doc->grand_total, 'payment_status' => $balance['status'] ?? 'Credit',
            'payments' => $doc->relationLoaded('payments') ? $doc->payments->map->only(['mode', 'amount', 'reference_no', 'cheque_date'])->values()->all() : [],
        ]);
    }

    /**
     * One document in full, for its page and its printed paper: the brand, size, colour and design of each label sold,
     * and the customer's city by name (it is kept as its Configuration number).
     */
    private function detail(DealerInvoice|DealerInvoiceReturn $doc): array
    {
        $doc->loadMissing('items.product.brand:id,name');
        $labels = Barcode::whereIn('id', $doc->items->pluck('barcode_id')->filter()->unique())->get(['id', 'barcode', 'size', 'color_name', 'design_no'])->keyBy('id');
        $variants = ProductVariant::with(['size:id,name', 'brand:id,name'])->whereIn('id', $doc->items->pluck('variant_id')->filter()->unique())->get()->keyBy('id');
        $data = $this->present($doc);
        foreach ($data['items'] as $i => $item) {
            $label = $labels->get($item['barcode_id']);
            $variant = $variants->get($item['variant_id']);
            $data['items'][$i] += [
                'barcode' => $label?->barcode, 'brand_name' => $variant?->brand?->name ?? $doc->items[$i]->product?->brand?->name,
                'size_name' => $variant?->size?->name ?? $label?->size, 'colour_name' => $label?->color_name, 'design_no' => $label?->design_no ?? $variant?->design_no,
            ];
        }
        if ($data['customer'] ?? null) {
            $data['customer'] = ConfigurationNames::fill([$data['customer']], ['city' => 'city'])[0];
        }

        return $data;
    }

    public function show($id)
    {
        $invoice = DealerInvoice::with(['customer', 'items.product.salesTax', 'items.product.tax', 'creator:id,name', 'payments', 'returns:id,dealer_invoice_id,return_no,status'])->find($id);
        if (! $invoice) {
            return response()->json(['success' => false, 'message' => 'Dealer invoice not found'], 404);
        }

        return response()->json(['success' => true, 'data' => $this->withReturnable($this->detail($invoice), $invoice)]);
    }

    /** What a return of this invoice may still take back: per line the pieces left and its GST %, for the whole invoice the amount left. */
    private function withReturnable(array $data, DealerInvoice $invoice): array
    {
        $returned = $this->returnedPieces($invoice->id);
        $rates = Tax::query()->pluck('rate')->map(fn ($rate) => (float) $rate)->unique()->sort()->values();
        foreach ($invoice->items as $i => $item) {
            $key = $this->pieceKey($item->product_id, $item->variant_id);
            $back = min((float) $item->quantity, (float) ($returned[$key] ?? 0)); // The same item on two lines: the first line is filled first.
            $returned[$key] = ($returned[$key] ?? 0) - $back;
            $billed = round((float) $item->quantity * (float) $item->price - (float) $item->discount, 2);
            $taxable = round((float) $item->total - (float) $item->tax_amount, 2);
            // Only the tax amount is kept on the line: the rate is the one of this store that gives it.
            $fits = fn (float $rate) => abs(LineTax::split($billed, $rate, (bool) $item->tax_inclusive)['tax'] - (float) $item->tax_amount) < 0.005;
            $own = (float) ($item->product?->salesTax ?? $item->product?->tax)?->rateForPrice((float) $item->price);
            $data['items'][$i]['tax_rate'] = $taxable <= 0 || $fits($own) ? $own : ($rates->first($fits) ?? round((float) $item->tax_amount / $taxable * 100, 2));
            $data['items'][$i]['left_qty'] = round((float) $item->quantity - $back, 3);
        }
        $data['bill_discount'] = max(0, round((float) $invoice->discount_amount - (float) $invoice->items->sum('discount'), 2));
        $data['left_amount'] = $this->leftToReturn($invoice);

        return $data;
    }

    /** @return array<string, float> pieces already returned from an invoice, by product and variant */
    private function returnedPieces(int $invoiceId): array
    {
        return DealerInvoiceReturnItem::whereHas('dealerInvoiceReturn', fn ($q) => $q->where('dealer_invoice_id', $invoiceId)->where('status', '!=', 'CANCELLED'))
            ->get()->groupBy(fn ($i) => $this->pieceKey($i->product_id, $i->variant_id))->map(fn ($g) => (float) $g->sum('quantity'))->all();
    }

    private function pieceKey(mixed $productId, mixed $variantId): string
    {
        return $productId.':'.($variantId ?: 0);
    }

    /** The invoice total less the returns made against it. */
    private function leftToReturn(DealerInvoice $invoice): float
    {
        return round((float) $invoice->grand_total - (float) DealerInvoiceReturn::where('dealer_invoice_id', $invoice->id)->where('status', '!=', 'CANCELLED')->sum('grand_total'), 2);
    }

    public function returnShow($id)
    {
        $return = DealerInvoiceReturn::with(['customer', 'items.product', 'creator:id,name', 'dealerInvoice:id,invoice_no'])->find($id);
        if (! $return) {
            return response()->json(['success' => false, 'message' => 'Dealer return not found'], 404);
        }

        return response()->json(['success' => true, 'data' => $this->detail($return)]);
    }

    public function store(Request $request)
    {
        return $this->saveDocument($request, false);
    }

    public function returnsStore(Request $request)
    {
        return $this->saveDocument($request, true);
    }

    private function saveDocument(Request $request, bool $isReturn): JsonResponse
    {
        $storeId = (int) $this->resolveStoreId($request, 1);
        try {
            $lines = $this->lines($request);
            $customerId = $this->customerId($request);
            $source = $isReturn ? $this->sourceInvoice($request, $customerId, $lines) : null;
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }
        $totals = $this->totals($request, $lines);
        try {
            $payments = $isReturn ? [] : $this->payments($request, (float) $totals['total']);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }
        $paidNow = round(array_sum(array_column($payments, 'amount')), 2);

        try {
            $document = DB::transaction(function () use ($request, $storeId, $isReturn, $lines, $customerId, $source, $totals, $payments, $paidNow) {
                if ($source) {
                    // Checked again with the invoice locked: another return or a cancel of it may have just finished.
                    DealerInvoice::whereKey($source->id)->lockForUpdate()->first(['id']);
                    $source = $this->sourceInvoice($request, $customerId, $lines);
                }
                // As on POS, a discount or a credit beyond the user's limit needs a supervisor/manager approval (HTTP 428,
                // then retried with the approval token). Dealer prices are wholesale, so only discounts typed on the bill
                // count; the whole invoice goes on the dealer's account, so all of it is credit. Checked inside the
                // transaction so each single-use token is locked and spent with this invoice.
                $used = [];
                $approvals = app(ApprovalService::class);
                if ($isReturn) {
                    // A return takes money off what the dealer owes, so it needs what a POS refund needs: the user's own refund
                    // limit, and leave to return goods without naming the invoice.
                    $used[] = $approvals->authorizeRefund($request->user(), $storeId, (float) $totals['total'], ! $source, $request->input('approvalToken'));
                } else {
                    $used[] = $approvals->authorizeDiscount($request->user(), $storeId, $this->discountBasket($lines, $totals), $request->input('approvalToken'));
                    // Only what is left on the dealer's account is credit; money paid now needs no credit approval.
                    $used[] = $approvals->authorizeCredit($request->user(), $storeId, max(0, round((float) $totals['total'] - $paidNow, 2)), $request->input('creditApprovalToken'));
                }
                $header = [
                    'store_id' => $storeId, 'customer_id' => $customerId, 'status' => 'COMPLETED',
                    'subtotal' => $totals['taxable'], 'discount_amount' => $totals['discount'], 'tax_amount' => $totals['tax'],
                    'other_charges' => $totals['charges'], 'grand_total' => $totals['total'],
                    'remarks' => $request->input('remarks'), 'created_by' => $request->user()?->id,
                ];
                $document = $isReturn
                    ? DealerInvoiceReturn::create($header + [
                        'return_no' => DocumentNumberService::resolve($request, $storeId, 'DRET'),
                        'dealer_invoice_id' => $source?->id,
                        'return_date' => $this->documentDate($request->input('returnAt') ?? $request->input('return_date')),
                    ])
                    : DealerInvoice::create($header + [
                        'invoice_no' => $request->input('invoice_no') ?: DocumentNumberService::resolve($request, $storeId, 'DINV'),
                        'invoice_date' => $this->documentDate($request->input('saleAt') ?? $request->input('invoice_date')),
                        'so_no' => $request->input('soNo') ?? $request->input('so_no'),
                    ]);

                $sellWithoutStock = ! $isReturn && StockRules::allowsSaleWithoutStock($storeId);
                foreach ($lines as $line) {
                    // Sale out, return in. Returned goods go back at the product's cost, like a POS return.
                    $stock = $this->stockService->adjust(
                        storeId: $storeId, productId: $line['product_id'], variantId: $line['variant_id'],
                        delta: $isReturn ? $line['qty'] : -$line['qty'],
                        referenceType: $isReturn ? 'DEALER_RETURN' : 'DEALER_INVOICE', referenceId: $document->id,
                        costPrice: $line['cost'], userId: $request->user()?->id, allowNegative: $sellWithoutStock,
                    );

                    $row = ['product_id' => $line['product_id'], 'variant_id' => $line['variant_id'], 'barcode_id' => $line['barcode_id'],
                        'quantity' => $line['qty'], 'price' => $line['price'], 'discount' => $line['discount'],
                        'tax_amount' => $line['tax_amount'], 'tax_inclusive' => $line['tax_inclusive'], 'total' => $line['total']];
                    $isReturn
                        ? DealerInvoiceReturnItem::create($row + ['dealer_invoice_return_id' => $document->id])
                        : DealerInvoiceItem::create($row + ['dealer_invoice_id' => $document->id, 'short_qty' => $sellWithoutStock ? StockRules::shortQty($line['qty'], (float) $stock->quantity) : 0]);
                }
                foreach ($payments as $payment) {
                    DealerInvoicePayment::create($payment + ['dealer_invoice_id' => $document->id]);
                }
                foreach ($used as $approval) {
                    $approval?->forceFill(['status' => 'used', 'used_at' => now(), 'payload' => [...($approval->payload ?? []), $isReturn ? 'dealer_invoice_return_id' : 'dealer_invoice_id' => $document->id]])->save();
                }

                return $document;
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        } catch (InsufficientStockException $e) {
            $name = Product::query()->whereKey($e->productId)->value('name') ?? "product {$e->productId}";

            return response()->json(['success' => false, 'message' => "Not enough stock for {$name}: {$e->available} available, {$e->requested} requested."], 422);
        }

        $document->load($isReturn ? ['customer', 'items.product', 'dealerInvoice:id,invoice_no'] : ['customer', 'items.product', 'payments']);

        return response()->json([
            'success' => true,
            'message' => $isReturn ? 'Dealer invoice return saved' : 'Dealer invoice saved',
            'data' => $this->detail($document),
        ], 201);
    }

    /** Cancels an invoice: its stock comes back and LedgerPoster drops its voucher (CANCELLED counts as closed). */
    public function destroy(Request $request, $id)
    {
        $invoice = DB::transaction(function () use ($id, $request) {
            // Locked before the checks: a second cancel, or a return of the same invoice, waits and then sees this one.
            $invoice = DealerInvoice::whereKey($id)->lockForUpdate()->first();
            abort_unless((bool) $invoice, 404, 'Dealer invoice not found');
            abort_if(strtoupper((string) $invoice->status) === 'CANCELLED', 422, 'This dealer invoice is already cancelled.');
            // Cancelling restores every invoiced unit, so goods already returned would come back twice.
            abort_if(DealerInvoiceReturn::where('dealer_invoice_id', $invoice->id)->where('status', '!=', 'CANCELLED')->exists(), 422,
                'This invoice has returns against it, so it cannot be cancelled. Return the remaining items instead.');
            // Money received on it would stay with the dealer's account and no longer show against any invoice.
            $receipts = DB::table('dealer_receipt_items as i')->join('dealer_receipts as r', 'r.id', '=', 'i.dealer_receipt_id')
                ->where('i.dealer_invoice_id', $invoice->id)->whereNotIn('r.status', ['CANCELLED', 'CANCELED'])->get(['r.receipt_no', 'i.amount']);
            abort_if($receipts->isNotEmpty(), 422, '₹'.number_format((float) $receipts->sum('amount'), 2).' was received on this invoice ('
                .$receipts->map(fn ($r) => DocumentNumberService::short($r->receipt_no, 'R'))->unique()->implode(', ')
                .'). Cancel the receipt in Sales > Dealer Receipt first, then cancel this invoice. The payment can be entered again on another invoice.');
            foreach ($invoice->items as $item) {
                // Same reference as the sale, so StockService restores the original FIFO batches.
                $this->stockService->adjust(
                    storeId: (int) $invoice->store_id, productId: (int) $item->product_id,
                    variantId: $item->variant_id ? (int) $item->variant_id : null, delta: (float) $item->quantity,
                    referenceType: 'DEALER_INVOICE', referenceId: $invoice->id, userId: $request->user()?->id,
                );
            }
            $invoice->update(['status' => 'CANCELLED', 'cancelled_at' => now(), 'cancelled_by' => $request->user()?->id]);

            return $invoice;
        });

        return response()->json(['success' => true, 'message' => 'Dealer invoice cancelled and its stock restored', 'data' => $this->present($invoice->fresh(['customer', 'items.product']))]);
    }

    /**
     * Items as the screens send them (barcodeId = the printed label, qty, price, discount = whole-line discount,
     * tax = GST %) or the older shape (product_id, quantity). Each resolves to this store's product and variant.
     *
     * @return array<int, array{product_id: int, variant_id: ?int, barcode_id: ?int, qty: float, price: float, discount: float, tax_amount: float, total: float, cost: float}>
     */
    private function lines(Request $request): array
    {
        $items = $request->input('items');
        if (! is_array($items) || $items === []) {
            throw ValidationException::withMessages(['items' => 'Add at least one product.']);
        }

        $lines = [];
        foreach (array_values($items) as $i => $item) {
            $qty = (float) ($item['qty'] ?? $item['quantity'] ?? 0);
            $price = (float) ($item['price'] ?? 0);
            $discount = (float) ($item['discount'] ?? 0);
            $sentRate = $item['tax'] ?? null;
            if ($qty <= 0 || $price < 0 || $discount < 0 || (float) $sentRate < 0 || (float) $sentRate > 100) {
                throw ValidationException::withMessages(["items.$i" => 'Each line needs a quantity above 0, and a price, discount and tax that are not negative.']);
            }

            $barcode = isset($item['barcodeId']) ? Barcode::find((int) $item['barcodeId']) : null;
            $productId = (int) ($barcode->product_id ?? $item['productId'] ?? $item['product_id'] ?? 0);
            $product = $productId ? Product::with(['salesTax', 'tax'])->find($productId) : null; // Store-scoped: another store's product is not found.
            if (! $product) {
                throw ValidationException::withMessages(["items.$i" => 'Product not found in this store.']);
            }
            // A line that names no tax is billed at the product's own sales tax, never silently at 0.
            $tax = $product->salesTax ?? $product->tax;
            $taxRate = (float) ($sentRate ?? $tax?->rateForPrice($price));
            $inclusive = filter_var($item['taxInclusive'] ?? ($sentRate === null && $tax?->sales_price_includes_tax), FILTER_VALIDATE_BOOLEAN);
            $variantId = $barcode->variant_id ?? $item['variantId'] ?? $item['variant_id'] ?? null;

            // Discount first, then tax: GST is charged on what the dealer is actually billed for (price less the discount).
            $subtotal = round($qty * $price, 2);
            $discount = min(round($discount, 2), $subtotal);
            ['tax' => $taxAmount, 'net' => $taxable] = LineTax::split(round($subtotal - $discount, 2), $taxRate, $inclusive);
            $lines[] = [
                'product_id' => $product->id, 'variant_id' => $variantId ? (int) $variantId : null, 'barcode_id' => $barcode?->id,
                'qty' => $qty, 'price' => $price, 'discount' => $discount, 'tax_amount' => $taxAmount,
                'total' => round($taxable + $taxAmount, 2), 'cost' => (float) ($product->cost_price ?? 0), 'subtotal' => $subtotal,
                'tax_inclusive' => $inclusive,
                // What the product's own tax makes of the same price: a lower total is a discount too.
                'own_total' => array_sum(LineTax::split(round($subtotal - $discount, 2), (float) $tax?->rateForPrice($price), (bool) $tax?->sales_price_includes_tax)),
            ];
        }

        return $lines;
    }

    /**
     * Money taken on the invoice now: [{mode, amount, reference_no?, card_type_id?, upi_provider_id?, cheque_date?}].
     * None means the whole invoice goes on the dealer's account (credit). Paid now cannot exceed the invoice.
     *
     * @return list<array<string, mixed>>
     */
    private function payments(Request $request, float $total): array
    {
        $request->validate([
            'payments' => 'nullable|array|max:10',
            'payments.*.mode' => 'required|in:'.implode(',', DealerInvoicePayment::MODES),
            'payments.*.amount' => 'required|numeric|min:0.01|max:999999999',
            'payments.*.reference_no' => 'nullable|string|max:100|required_if:payments.*.mode,CHEQUE',
            'payments.*.card_type_id' => 'nullable|integer',
            'payments.*.upi_provider_id' => 'nullable|integer',
            'payments.*.cheque_date' => 'nullable|date',
        ], ['payments.*.reference_no.required_if' => 'Enter the cheque number.']);
        $payments = array_map(fn ($p) => [
            'mode' => $p['mode'], 'amount' => round((float) $p['amount'], 2), 'reference_no' => $p['reference_no'] ?? null,
            'card_type_id' => $p['card_type_id'] ?? null, 'upi_provider_id' => $p['upi_provider_id'] ?? null, 'cheque_date' => $p['cheque_date'] ?? null,
        ], array_values((array) $request->input('payments', [])));
        if (array_sum(array_column($payments, 'amount')) > $total + 0.005) {
            throw ValidationException::withMessages(['payments' => 'The payment is more than the invoice total (₹'.number_format($total, 2).').']);
        }

        return $payments;
    }

    /** Same arithmetic as the screens: line totals + extra tax lines - tax discount - additional discount + charges. */
    private function totals(Request $request, array $lines): array
    {
        $extraTax = 0.0;
        $taxDiscount = 0.0;
        foreach ((array) $request->input('taxLines', []) as $taxLine) {
            $rate = (float) (Tax::query()->whereKey($taxLine['taxTypeId'] ?? 0)->value('rate') ?? 0);
            $value = max(0, (float) ($taxLine['taxValue'] ?? 0));
            $lineDiscount = max(0, (float) ($taxLine['taxDiscount'] ?? 0));
            $taxDiscount += $lineDiscount;
            $extraTax += round(max(0, $value - $lineDiscount) * $rate / 100, 2);
        }
        $addlDiscount = max(0, (float) $request->input('addlDiscount', 0));
        $charges = max(0, (float) $request->input('addlCharge', 0));
        $lineTotal = array_sum(array_column($lines, 'total'));

        return [
            'subtotal' => round(array_sum(array_column($lines, 'subtotal')), 2),
            // The bill's saved subtotal: without the tax that is inside a price, so subtotal - discount + tax is the total.
            'taxable' => round(array_sum(array_map(fn ($line) => $line['subtotal'] - ($line['tax_inclusive'] ? $line['tax_amount'] : 0), $lines)), 2),
            'discount' => round(array_sum(array_column($lines, 'discount')) + $taxDiscount + $addlDiscount, 2),
            'tax' => round(array_sum(array_column($lines, 'tax_amount')) + $extraTax, 2),
            'charges' => round($charges, 2),
            'total' => max(0, round($lineTotal + $extraTax - $taxDiscount - $addlDiscount + $charges, 2)),
        ];
    }

    /** The bill's discounts as a percentage, in ApprovalService's basket shape: the deepest line, or the whole bill. */
    private function discountBasket(array $lines, array $totals): array
    {
        $percent = fn (float $discount, float $value) => $value > 0 ? round($discount / $value * 100, 2) : 0.0;
        $max = $percent($totals['discount'], $totals['subtotal']);
        $basketLines = [];
        foreach ($lines as $index => $line) {
            $linePercent = max($percent($line['discount'], $line['subtotal']), $percent($line['own_total'] - $line['total'], $line['own_total']));
            $max = max($max, $linePercent);
            if ($linePercent > 0) {
                $basketLines[] = ['index' => $index, 'product' => Product::query()->whereKey($line['product_id'])->value('name'), 'reference_price' => $line['price'],
                    'unit_price' => round(($line['subtotal'] - $line['discount']) / max(0.0001, $line['qty']), 2), 'qty' => $line['qty'], 'discount_percent' => $linePercent];
            }
        }

        return ['max_percent' => $max, 'lines' => $basketLines];
    }

    private function customerId(Request $request): int
    {
        $id = (int) ($request->input('customerId') ?? $request->input('customer_id') ?? 0);
        if (! $id || ! Customer::find($id)) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer from this store.']);
        }

        return $id;
    }

    /** A return may name the invoice it reverses; then it must be that customer's, live, and not exceed what was sold, in pieces or in money. */
    private function sourceInvoice(Request $request, int $customerId, array $lines): ?DealerInvoice
    {
        $id = $request->input('dealerInvoiceId') ?? $request->input('dealer_invoice_id');
        if (! $id) {
            return null;
        }
        $invoice = DealerInvoice::with('items')->whereKey($id)->first();
        if (! $invoice || strtoupper((string) $invoice->status) === 'CANCELLED' || (int) $invoice->customer_id !== $customerId) {
            throw ValidationException::withMessages(['dealerInvoiceId' => 'That invoice is not a live invoice for this customer.']);
        }
        $returned = $this->returnedPieces($invoice->id);
        $sold = $invoice->items->groupBy(fn ($i) => $this->pieceKey($i->product_id, $i->variant_id))->map(fn ($g) => (float) $g->sum('quantity'));
        $asked = collect($lines)->groupBy(fn ($l) => $this->pieceKey($l['product_id'], $l['variant_id']))->map(fn ($g) => (float) $g->sum('qty'));
        foreach ($asked as $key => $qty) {
            if ($qty + ($returned[$key] ?? 0) > ($sold[$key] ?? 0) + 0.0001) {
                throw ValidationException::withMessages(['items' => 'You cannot return more than was invoiced on '.DocumentNumberService::short($invoice->invoice_no, 'D').'.']);
            }
        }
        // Up to a rupee of difference comes from rounding a discount over the pieces.
        $left = $this->leftToReturn($invoice);
        if ($this->totals($request, $lines)['total'] > $left + 1) {
            throw ValidationException::withMessages(['items' => 'This return is more than what is left of invoice '.DocumentNumberService::short($invoice->invoice_no, 'D')
                .' (₹'.number_format(max(0, $left), 2).'). Check the price, the discount and the charge.']);
        }

        return $invoice;
    }

    private function documentDate(mixed $value): string
    {
        try {
            return $value ? Carbon::parse($value)->setTimezone(config('app.business_timezone'))->toDateString() : now(config('app.business_timezone'))->toDateString();
        } catch (\Throwable) {
            return now(config('app.business_timezone'))->toDateString();
        }
    }

    public function nextBillNo(Request $request)
    {
        $storeId = (int) $this->resolveStoreId($request, 1);
        $nextNo = DocumentNumberService::short(DocumentNumberService::peek($storeId, 'DINV'), 'D');

        return response()->json([
            'success' => true,
            'data' => $nextNo,
            'next_bill_no' => $nextNo,
        ]);
    }

    public function nextReturnNo(Request $request)
    {
        $storeId = (int) $this->resolveStoreId($request, 1);
        $nextNo = DocumentNumberService::short(DocumentNumberService::peek($storeId, 'DRET'), 'DR');

        return response()->json([
            'success' => true,
            'data' => $nextNo,
            'next_return_no' => $nextNo,
        ]);
    }
}
