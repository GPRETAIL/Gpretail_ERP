<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Exceptions\PosReturnNotReturnableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StorePosReturnRequest;
use App\Models\Barcode;
use App\Models\GiftCredit;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Documents\DocumentNumberService;
use App\Services\Pos\PosReturnWriter;
use App\Services\Sales\GiftCreditService;
use App\Support\BusinessDay;
use App\Support\ConfigurationNames;
use App\Support\CostFields;
use App\Support\GroupAggregationService;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;

class PosReturnController extends Controller
{
    private const SLIP = ['posSale.appliedReturn', 'posSale.customer', 'posSale.settlement', 'posSale.user:id,name', 'customer', 'items.product', 'items.barcode:id,barcode', 'creator:id,name'];

    public const DUE_ADJUSTED_MESSAGE = 'This return was taken off what the customer owed on its own bill, so it cannot be used on another bill.';

    public function __construct(
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    private function filteredQuery(Request $request)
    {
        // A bill always comes with its customer, cashier, settlement and what is left to pay.
        $query = PosReturn::with(['posSale.appliedReturn', 'posSale.customer', 'posSale.settlement', 'posSale.user:id,name', 'customer', 'items.product', 'items.barcode:id,barcode', 'creator:id,name']);

        // Same gap PurchaseInvoiceController had: never scoped by store, so every
        // store's returns were returned regardless of X-Company-Scope-Id.
        $storeId = $request->header('X-Company-Scope-Id');
        if ($storeId && $storeId !== 'all') {
            $query->where('store_id', $storeId);
        }

        if ($request->filled('from') && $request->filled('to')) {
            $query->whereBetween('return_date', BusinessDay::range($request->input('from'), $request->input('to')));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('return_no', 'like', "%{$search}%")
                    ->orWhereHas('posSale', fn ($sale) => $sale->where(fn ($number) => $number->billNumber($search)->orWhere('invoice_no', 'like', "%{$search}%")))
                    ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                    ->orWhereHas('items.product', fn ($product) => $product->where('name', 'like', "%{$search}%"));
                // The number the list and the return slip show: RR/57.
                if (preg_match('/^r[ro]\/?(\d+)$/i', $search, $parts)) {
                    $q->orWhere('id', (int) $parts[1]);
                }
            });
        }

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'pos_returns', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    /** Every reply of these pages: without cost and margin when the role may not see them. */
    public function callAction(string $method, array $parameters): mixed
    {
        return CostFields::hide($this->{$method}(...array_values($parameters)), request()->user());
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        if ($request->boolean('all') || $request->input('limit') == 500 || $request->input('limit') == 1000) {
            [$items, $whole] = WholeList::read($query, $request, ['return_date' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => $this->listRows($items),
                ...$whole,
            ]);
        }

        $result = $this->paginationService->paginate($query, 'pos_returns', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'return_date', 'return_no', 'grand_total', 'created_at'],
        ]);

        $result['data'] = $this->listRows($result['data']);

        return response()->json($result);
    }

    public function store(StorePosReturnRequest $request)
    {
        $storeId = (int) $this->resolveStoreId($request, 1);
        try {
            $return = app(PosReturnWriter::class)->write($request, $storeId, [
                'standalone' => $request->boolean('standalone'),
                'sourcePosSaleId' => $request->input('sourcePosSaleId'),
                'items' => $request->input('items', []),
                'customerId' => $request->input('customerId'),
                'customerName' => $request->input('customerName'),
                'customerMobile' => $request->input('customerMobile'),
                'refundMode' => $request->input('refundMode', 'CASH'),
                'returnReasonId' => $request->input('returnReasonId'),
                'returnReasonName' => $request->input('returnReasonName'),
                'approvalToken' => $request->input('approvalToken'),
            ]);
        } catch (PosReturnNotReturnableException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'POS Return processed successfully',
            'data' => $this->withDisplayReturnNo($return->load(self::SLIP), true),
        ], 201);
    }

    /** The return with the names its list, export and slip show. */
    private function listRows(iterable $returns): array
    {
        return ConfigurationNames::fill(collect($returns)->map(fn ($return) => $this->withDisplayReturnNo($return)), ['counter_id' => 'counter_name']);
    }

    private function withDisplayReturnNo(PosReturn $return, bool $withCreditNote = false): array
    {
        $data = $return->toArray();
        $data['display_return_no'] = 'RR/'.$return->id;
        $data['source_bill_no'] = $return->posSale?->bill_no; // As printed on the bill.
        $data['return_at'] = $data['return_date'];
        $data['user_name'] = $return->creator?->name;
        $data['total_qty'] = round((float) $return->items->sum('quantity'), 3);
        $data['amount'] = (float) $return->total_refund;
        // The credit note this return was issued as, for the receipt (null for a cash refund). Not for lists: one lookup each.
        $note = $withCreditNote ? GiftCredit::where('store_id', $return->store_id)->where('source_pos_return_id', $return->id)->first() : null;
        $data['credit_note'] = $note ? [
            'number' => $note->number, 'display_number' => app(GiftCreditService::class)->displayNumber($note),
            'amount' => (float) $note->original_amount, 'expires_on' => $note->expires_on?->toDateString(),
        ] : null;

        return $data;
    }

    public function show($id)
    {
        $return = PosReturn::with(self::SLIP)->find($id);

        if (! $return) {
            return response()->json([
                'success' => false,
                'message' => 'POS Return not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->withDisplayReturnNo($return, true),
        ]);
    }

    public function nextReturnNo(Request $request)
    {
        $storeId = (int) $this->resolveStoreId($request, 1);
        $nextNo = DocumentNumberService::peek($storeId, 'RET');

        return response()->json([
            'success' => true,
            'data' => $nextNo,
            'next_return_no' => $nextNo,
        ]);
    }

    public function sourceBill(Request $request)
    {
        $billNo = $request->input('billNo') ?? $request->input('bill_no') ?? $request->input('invoice_no');
        $matches = PosSale::with(['appliedReturn', 'customer'])->billNumber((string) $billNo)->get();
        abort_if($matches->count() > 1, 422, 'Select a store before looking up this bill number.');
        $sale = $matches->first();

        if (! $sale) {
            return response()->json([
                'success' => false,
                'message' => 'Bill not found: '.$billNo,
            ], 404);
        }

        $items = collect(app(PosReturnWriter::class)->billLines($sale->id))->map(function ($entry) {
            ['line' => $item, 'sold' => $sold, 'returned' => $returned] = $entry;
            $remaining = max(0, round($sold['quantity'] - $returned['quantity'], 3));

            return [
                'saleItemId' => $item->id, // Two sizes of one product are two lines: the return says which one came back.
                'productId' => $item->product_id,
                'variantId' => $item->variant_id,
                'barcodeId' => $item->barcode_id,
                'barcode' => $item->barcode?->barcode ?: $item->product?->barcode,
                'productName' => $item->product?->name,
                'qty' => $remaining,
                'maxQty' => $remaining,
                'originalQty' => $sold['quantity'],
                'returnedQty' => round($returned['quantity'], 3),
                'price' => (float) $item->selling_price,
                'tax' => (float) $item->tax_rate,
                // The line's own total says whether its price had the tax in it.
                'taxInclusive' => (float) $item->tax_amount > 0 && abs((float) $item->subtotal - round((float) $item->quantity * (float) $item->selling_price - (float) $item->discount, 2)) < 0.005,
                'cost' => (float) ($item->cost_price ?? 0),
                'discount' => (float) $item->discount,
                // What the customer paid for the whole line, and what of it is not refunded yet.
                'linePaid' => $sold['paid'],
                'refundLeft' => round(max(0, $sold['paid'] - $returned['paid']), 2),
            ];
        })->filter(fn ($i) => $i['maxQty'] > 0)->values();

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $sale->id,
                'billNo' => $sale->bill_no,
                'invoiceNo' => $sale->invoice_no,
                'customerId' => $sale->customer_id,
                'customerName' => $sale->customer?->name,
                'customerMobile' => $sale->customer?->phone,
                // Still owed on the bill: the refund comes off this first, only the rest is paid back.
                'dueAmount' => $sale->remaining_amount,
                'items' => $items,
            ],
        ]);
    }

    public function sourceByBarcode(Request $request)
    {
        $barcode = trim((string) $request->input('barcode'));

        // Not filtered by is_active - a standalone return is precisely the
        // case where a PIECE unit's barcode was deactivated when it sold;
        // scanning it here to return it is expected to find it regardless.
        $label = $barcode === '' ? null : Barcode::where('barcode', $barcode)->with('product.tax')->first();
        $product = $label?->product;
        $variant = null;
        if (! $product && $barcode !== '') {
            // The size/variant's own code (VAR-...), then the item's code.
            $variant = ProductVariant::findByCode($barcode);
            $product = $variant?->product ?? Product::with('tax')
                ->where(fn ($q) => $q->where('barcode', $barcode)->orWhere('code', $barcode)->orWhere('sku', $barcode))
                ->first();
        }

        if (! $product) {
            return response()->json([
                'success' => false,
                'message' => 'Product not found for barcode '.$barcode,
            ], 404);
        }

        $price = (float) ($label ? $label->selling_price : ((float) $product->selling_price ?: $variant?->selling_price));

        return response()->json([
            'success' => true,
            'data' => [
                'standalone' => true,
                'items' => [[
                    'productId' => $product->id,
                    'variantId' => $label ? $label->variant_id : $variant?->id,
                    'barcodeId' => $label?->id,
                    // A label printed for one single piece: scanning it twice is still one piece.
                    'singlePiece' => $label && strtoupper((string) ($product->selling_mode ?: 'PIECE')) === 'PIECE',
                    'barcode' => $label->barcode ?? $variant->barcode ?? $product->barcode,
                    'productName' => $product->name,
                    'qty' => 1,
                    'maxQty' => null,
                    'price' => $price,
                    'tax' => $product->tax ? $product->tax->rateForPrice($price) : 0,
                    'taxInclusive' => (bool) $product->tax?->sales_price_includes_tax,
                    'cost' => (float) $product->cost_price,
                    'discount' => 0,
                ]],
            ],
        ]);
    }

    public function returnProductBarcode(Request $request)
    {
        return $this->sourceByBarcode($request);
    }

    public function lookupCredit(Request $request)
    {
        $storeId = $this->resolveStoreId($request, 1);
        $raw = trim((string) $request->input('returnNo', ''));
        $id = (int) preg_replace('/^r[ro]\//i', '', $raw);

        $return = PosReturn::with('customer')
            ->where('id', $id)
            ->where('store_id', $storeId)
            ->whereNull('credit_applied_to_sale_id')
            ->first();

        if (! $return) {
            return response()->json([
                'success' => false,
                'message' => 'POS return not found or already applied',
            ], 404);
        }
        if ((float) $return->due_adjusted > 0) {
            return response()->json(['success' => false, 'message' => self::DUE_ADJUSTED_MESSAGE], 422);
        }
        // A return issued as a credit note is used by the note's own number, so it can never be used twice.
        if ($note = GiftCredit::where('store_id', $storeId)->where('source_pos_return_id', $return->id)->first()) {
            return response()->json([
                'success' => false,
                'message' => 'This return was issued as credit note '.app(GiftCreditService::class)->displayNumber($note).'. Use that number in the payment step.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $return->id,
                'returnNo' => $return->return_no,
                'displayReturnNo' => 'RR/'.$return->id,
                'amount' => (float) $return->total_refund,
                'customerId' => $return->customer_id,
                'customerName' => $return->customer?->name,
                'customerMobile' => $return->customer?->phone,
                'billId' => $return->pos_sale_id,
                'items' => $return->items()->with('product')->get()->map(fn ($i) => [
                    'productId' => $i->product_id,
                    'productName' => $i->product?->name,
                    'qty' => (float) $i->quantity,
                    'price' => (float) $i->refund_price,
                ]),
            ],
        ]);
    }
}
