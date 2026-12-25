<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\QuickCreateCustomerRequest;
use App\Http\Requests\Crm\StoreCustomerOrderRequest;
use App\Http\Requests\Crm\UpdateCustomerOrderRequest;
use App\Models\Customer;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderCommunication;
use App\Models\CustomerOrderItem;
use App\Models\Product;
use App\Models\Stock;
use App\Services\Documents\DocumentNumberService;
use App\Services\Sales\BusinessDate;
use App\Services\Settings\ChangeLog;
use App\Support\ConfigurationNames;
use App\Support\GroupAggregationService;
use App\Support\ImportNumber;
use App\Support\ImportRow;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerOrderController extends Controller
{
    /** Order columns that may be left empty, with the names the page may send them under. */
    private const OPTIONAL_FIELDS = [
        'supplier_id' => ['supplierId', 'supplier_id'], 'salesman_id' => ['receivedById', 'salesmanId', 'salesman_id'],
        'counter_id' => ['counterId', 'counter_id'], 'location_id' => ['locationId', 'location_id'], 'city_id' => ['cityId', 'city_id'],
        'delivery_date' => ['deliveryDate', 'delivery_date'], 'notes' => ['remarks', 'notes'],
    ];

    /** Configuration numbers on an order, and the names the list shows for them. */
    private const NAMED = ['location_id' => 'location_name', 'counter_id' => 'counter_name', 'city_id' => 'city_name'];

    public function __construct(
        protected PaginationService $paginationService,
        protected GroupAggregationService $groupAggregationService,
    ) {}

    private function filteredQuery(Request $request)
    {
        $storeId = $request->header('X-Company-Scope-Id');
        $query = CustomerOrder::with(['customer', 'items.product', 'salesman', 'supplier', 'creator'])
            ->when($storeId && $storeId !== 'all', fn ($q) => $q->where('store_id', $storeId));

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('order_no', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('order_date', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('order_date', '<=', $request->input('to_date'));
        }

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'customer_orders', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request)->with('store:id,name')->withSum('items as total_qty', 'quantity');

        if ($request->boolean('all') || in_array($request->input('limit'), ['500', '1000', 500, 1000])) {
            [$items, $whole] = WholeList::read($query, $request, ['order_date' => 'desc', 'id' => 'desc']);

            return response()->json([
                'success' => true,
                'data' => ConfigurationNames::fill($items, self::NAMED),
                ...$whole,
            ]);
        }

        $paginated = $this->paginationService->paginate($query, 'customer_orders', $request, [
            'default_sort' => 'id',
            'default_order' => 'desc',
            'allowed_sorts' => ['id', 'order_date', 'order_no', 'total_amount', 'created_at'],
        ]);

        return response()->json([...$paginated, 'data' => ConfigurationNames::fill($paginated['data'] ?? [], self::NAMED)]);
    }

    public function store(StoreCustomerOrderRequest $request)
    {
        $storeId = $request->header('X-Company-Scope-Id', $request->input('companyId', 1));

        $order = DB::transaction(function () use ($request, $storeId) {
            $customerId = $this->customerId($request->all());

            // Generate order_no if not supplied
            $orderNo = $request->input('orderNo') ?: $request->input('order_no');
            if (! $orderNo) {
                $orderNo = DocumentNumberService::resolve($request, (int) $storeId, 'ORD');
            }

            $itemsData = $request->input('items', []);
            $totalAmount = array_sum(array_map(fn ($item) => $this->lineTotals($item)['total'], $itemsData));

            $discountAmount = (float) ($request->input('discountAmount') ?? $request->input('discount_amount') ?? 0);
            $netAmount = max(0, $totalAmount - $discountAmount);
            $advancePaid = $this->advancePaid($request) ?? 0.0;

            $customerOrder = CustomerOrder::create([
                'store_id' => $storeId,
                'customer_id' => $customerId,
                'supplier_id' => $request->input('supplierId') ?: $request->input('supplier_id'),
                'salesman_id' => $request->input('receivedById') ?: ($request->input('salesmanId') ?: $request->input('salesman_id')),
                'counter_id' => $request->input('counterId') ?: $request->input('counter_id'),
                'location_id' => $request->input('locationId') ?: $request->input('location_id'),
                'city_id' => $request->input('cityId') ?: $request->input('city_id'),
                'order_no' => $orderNo,
                'order_date' => $request->input('orderDate') ?: $request->input('order_date') ?: BusinessDate::today()->toDateString(),
                'delivery_date' => $request->input('deliveryDate') ?: $request->input('delivery_date'),
                'total_amount' => $totalAmount,
                'discount_amount' => $discountAmount,
                'net_amount' => $netAmount,
                'advance_paid' => $advancePaid,
                'balance_due' => max(0, $netAmount - $advancePaid),
                'payments' => $request->input('payments', []),
                'status' => $request->input('status', 'PENDING'),
                'notes' => $request->input('remarks') ?? $request->input('notes'),
                'created_by' => $request->user()->id ?? 1,
            ]);

            $this->saveItems($customerOrder, $itemsData);
            $this->saveCommunications($customerOrder, $request->input('communications', []), $request->user()?->id);

            return $customerOrder;
        });

        return response()->json([
            'success' => true,
            'message' => 'Customer order created successfully',
            'data' => $order->load(['customer', 'items.product', 'salesman', 'supplier', 'communications']),
        ], 201);
    }

    public function show(int|string $id)
    {
        $order = CustomerOrder::with(['customer', 'items.product', 'salesman', 'supplier', 'creator', 'communications'])->find($id);

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Customer order not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $order,
        ]);
    }

    public function update(UpdateCustomerOrderRequest $request, int|string $id)
    {
        $order = CustomerOrder::find($id);

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Customer order not found',
            ], 404);
        }

        ChangeLog::edit($order, function () use ($request, $order) {
            $updates = array_filter([
                'customer_id' => $request->input('customerId') ?: $request->input('customer_id'),
                'order_date' => $request->input('orderDate') ?: $request->input('order_date'),
                'status' => $request->input('status'),
                'advance_paid' => $this->advancePaid($request),
                'payments' => $request->input('payments'),
            ], fn ($v) => $v !== null);
            // These may be emptied: a field the page sends blank is saved blank.
            foreach (self::OPTIONAL_FIELDS as $column => $names) {
                foreach ($names as $name) {
                    if ($request->exists($name)) {
                        $updates[$column] = $request->input($name) ?: null;
                        break;
                    }
                }
            }

            // A full edit-save from CrmCustomerOrderForm.jsx resends the
            // whole items list - replace rather than merge, same "full
            // replace" semantics as the rest of this form's edit flow.
            if ($request->has('items')) {
                $itemsData = $request->input('items', []);
                $totalAmount = array_sum(array_map(fn ($item) => $this->lineTotals($item)['total'], $itemsData));
                $discountAmount = (float) ($request->input('discountAmount') ?? $order->discount_amount);
                $updates['discount_amount'] = $discountAmount;
                $updates['total_amount'] = $totalAmount;
                $updates['net_amount'] = max(0, $totalAmount - $discountAmount);

                $order->items()->delete();
                $this->saveItems($order, $itemsData);
            }

            if ($request->has('communications')) {
                $order->communications()->delete();
                $this->saveCommunications($order, $request->input('communications', []), $request->user()?->id);
            }

            $updates['balance_due'] = max(0, (float) ($updates['net_amount'] ?? $order->net_amount) - (float) ($updates['advance_paid'] ?? $order->advance_paid));
            $order->update($updates);
        });

        return response()->json([
            'success' => true,
            'message' => 'Customer order updated successfully',
            'data' => $order->load(['customer', 'items.product', 'salesman', 'communications']),
        ]);
    }

    public function destroy(int|string $id)
    {
        $order = CustomerOrder::find($id);

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Customer order not found',
            ], 404);
        }

        DB::transaction(function () use ($order) {
            ChangeLog::keep($order);
            $order->communications()->delete();
            $order->items()->delete();
            $order->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Customer order deleted successfully',
        ]);
    }

    public function bulk(Request $request)
    {
        // See CustomerController::bulk() - UploadImportButton posts the
        // row array as the raw JSON body, not wrapped in {rows: [...]}.
        $rows = $request->input('rows') ?? $request->all();
        $storeId = $this->resolveStoreId($request, 1);

        $created = DB::transaction(function () use ($rows, $storeId) {
            $count = 0;
            $reader = new ImportRow('customer_orders'); // Names and dates as typed. The amounts are read below.

            foreach (array_values($rows) as $index => $row) {
                if (empty($row['customerId']) && empty($row['customerName']) && empty($row['customerMobile'])) {
                    continue;
                }
                try {
                    $row = $reader->read($row);
                } catch (ValidationException $e) {
                    throw ImportRow::refused($index, $e);
                }
                $customerId = $this->customerId($row);
                [$total, $net, $paid] = array_map(function (mixed $cell) use ($index): float {
                    $amount = ($cell ?? '') === '' ? 0.0 : ImportNumber::from($cell);

                    return $amount ?? throw ValidationException::withMessages(['rows' => 'Excel row '.($index + 2).": \"$cell\" is not an amount. Correct it in the file and upload again."]);
                }, [$row['totalAmount'] ?? null, $row['netAmount'] ?? $row['totalAmount'] ?? null, $row['paidAmount'] ?? null]);

                // Bulk import can mint many ORD numbers in one request -- deliberately
                // uses plain next() rather than resolve(), since resolve()'s replay-stash
                // only tracks one number per prefix per request and would only preserve
                // the last row's number if this request were ever captured and replayed.
                // Still collision-safe day-to-day; just not replay-aware for this endpoint.
                CustomerOrder::create([
                    'store_id' => $storeId,
                    'customer_id' => $customerId,
                    'order_no' => $row['orderNo'] ?? DocumentNumberService::next((int) $storeId, 'ORD'),
                    'order_date' => $row['orderDate'] ?? BusinessDate::today()->toDateString(),
                    'delivery_date' => $row['deliveryDate'] ?? null,
                    'total_amount' => $total,
                    'net_amount' => $net,
                    'advance_paid' => $paid,
                    'balance_due' => (float) ($row['balanceAmount'] ?? max(0, $net - $paid)),
                    'status' => ($row['status'] ?? '') ?: 'PENDING',
                    'supplier_id' => ($row['supplierId'] ?? null) ?: null,
                    'salesman_id' => ($row['receivedById'] ?? null) ?: null,
                    'counter_id' => ($row['counterId'] ?? null) ?: null,
                    'location_id' => ($row['locationId'] ?? null) ?: null,
                    'city_id' => ($row['cityId'] ?? null) ?: null,
                    'notes' => ($row['remarks'] ?? null) ?: null,
                    'created_by' => auth()->id(),
                ]);
                $count++;
            }

            return $count;
        });

        return response()->json([
            'success' => true,
            'message' => "{$created} customer order(s) imported successfully",
            'created' => $created,
            'data' => ['imported' => $created],
        ], 201);
    }

    public function nextOrderNo(Request $request)
    {
        $storeId = (int) $this->resolveStoreId($request, 1);

        return response()->json([
            'success' => true,
            'data' => [
                'orderNo' => DocumentNumberService::peekSeq($storeId, 'ORD'),
                'formattedOrderNo' => DocumentNumberService::peek($storeId, 'ORD'),
            ],
        ]);
    }

    public function customerQuickCreate(QuickCreateCustomerRequest $request)
    {
        $customer = Customer::create([
            'name' => $request->input('name'),
            'phone' => $request->input('contactNo') ?: $request->input('phone'),
            'email' => $request->input('email'),
            'city' => $request->input('cityId') ?: $request->input('city'),
            'gstin' => $request->input('gstNo') ?: $request->input('gstin'),
            'address' => $request->input('area') ?: $request->input('address'),
            'is_active' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Customer created successfully',
            'data' => $this->pickerRow($customer),
        ], 201);
    }

    public function customerSearch(Request $request)
    {
        $query = Customer::query()->where('is_active', true);

        if ($request->filled('query') || $request->filled('search')) {
            $s = $request->input('query') ?: $request->input('search');
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%")
                    ->orWhere('code', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%");
            });
        }

        // The page's own search boxes: each one narrows the list.
        foreach (['name' => 'name', 'contactNo' => 'phone', 'area' => 'address'] as $box => $column) {
            if ($request->filled($box)) {
                $query->where($column, 'like', '%'.trim((string) $request->input($box)).'%');
            }
        }

        return response()->json([
            'success' => true,
            'data' => $query->orderBy('name')->limit(50)->get()->map(fn (Customer $customer) => $this->pickerRow($customer)),
        ]);
    }

    public function stockAvailability(Request $request)
    {
        $storeId = $this->resolveStoreId($request, 1);
        $productId = $request->input('productId') ?: $request->input('product_id');
        $name = trim((string) $request->input('productName'));

        // Every size and colour of the chosen product counts; without a product there is nothing to count.
        $availableQty = $productId || $name !== ''
            ? (float) Stock::where('store_id', $storeId)
                ->when($productId, fn ($q) => $q->where('product_id', $productId), fn ($q) => $q->whereIn('product_id', Product::where('name', $name)->select('id')))
                ->sum('quantity')
            : 0;

        return response()->json([
            'success' => true,
            'data' => [
                'availableQty' => $availableQty,
                'inStock' => $availableQty > 0,
            ],
        ]);
    }

    public function stockProducts(Request $request)
    {
        $query = Product::with(['brand', 'category', 'variants'])
            ->where('is_active', true);

        if ($request->filled('search')) {
            $s = trim($request->input('search'));
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                    ->orWhere('code', 'like', "%{$s}%")
                    ->orWhere('sku', 'like', "%{$s}%")
                    ->orWhere('barcode', 'like', "%{$s}%");
            });
        }

        $products = $query->orderBy('name')->limit(200)->get();

        return response()->json([
            'success' => true,
            'data' => $products,
        ]);
    }

    /** The chosen customer, or the one with that mobile number, or a new one. */
    private function customerId(array $in): int
    {
        if ($id = ($in['customerId'] ?? null) ?: ($in['customer_id'] ?? null)) {
            return (int) $id;
        }
        $phone = trim((string) (($in['customerMobile'] ?? null) ?: ($in['customerPhone'] ?? '')));
        $name = trim((string) ($in['customerName'] ?? ''));
        if ($phone === '' && $name === '') {
            throw ValidationException::withMessages(['customerId' => 'Choose a customer, or enter the mobile number.']);
        }
        $new = [
            'name' => $name !== '' ? $name : $phone,
            'address' => $in['customerAddress'] ?? null,
            'city' => ($in['cityId'] ?? null) ?: ($in['customerCity'] ?? null),
            'gstin' => $in['customerGst'] ?? null,
            'is_active' => true,
        ];

        // Without a number there is nothing to recognise a customer by, so nobody else's record is reused.
        return ($phone === '' ? Customer::create($new) : Customer::firstOrCreate(['phone' => $phone], $new))->id;
    }

    /** What the customer has paid: the payment lines when they are sent, else the amount given. Null when neither is sent. */
    private function advancePaid(Request $request): ?float
    {
        if (is_array($request->input('payments'))) {
            $lines = round(array_sum(array_map(fn ($p) => max(0, (float) ($p['amount'] ?? 0)), $request->input('payments'))), 2);
            if ($lines > 0 || $request->input('advancePaid') === null) {
                return $lines;
            }
        }
        $given = $request->input('advancePaid') ?? $request->input('advance_paid');

        return $given === null ? null : (float) $given;
    }

    /** @return array{quantity: float, price: float, tax_amount: float, total: float} */
    private function lineTotals(array $item): array
    {
        $qty = (float) ($item['qty'] ?? $item['quantity'] ?? 1);
        $price = (float) ($item['price'] ?? 0);
        $tax = (float) ($item['taxAmount'] ?? $item['tax_amount'] ?? 0);

        return ['quantity' => $qty, 'price' => $price, 'tax_amount' => $tax, 'total' => ($qty * $price) + $tax];
    }

    private function saveItems(CustomerOrder $order, array $items): void
    {
        foreach ($items as $item) {
            $line = ['customer_order_id' => $order->id, ...$this->lineTotals($item), 'product_id' => $item['productId'] ?? $item['product_id'] ?? null];
            foreach (['product_name' => 'productName', 'brand_id' => 'brandId', 'brand_name' => 'brandName', 'style_id' => 'styleId', 'style_name' => 'styleName',
                'size_id' => 'sizeId', 'size_name' => 'sizeName', 'colour_id' => 'colourId', 'colour_name' => 'colourName', 'design_no' => 'designNo'] as $column => $name) {
                $line[$column] = $item[$name] ?? $item[$column] ?? null;
            }
            CustomerOrderItem::create($line);
        }
    }

    private function saveCommunications(CustomerOrder $order, array $communications, ?int $userId): void
    {
        foreach ($communications as $comm) {
            $message = $comm['note'] ?? $comm['communicationMessage'] ?? $comm['message'] ?? null;
            if (empty($message)) {
                continue;
            }
            CustomerOrderCommunication::create([
                'customer_order_id' => $order->id,
                'communication_date' => $comm['date'] ?? $comm['communicationDate'] ?? now()->toDateString(),
                'communication_person' => $comm['person'] ?? $comm['communicationPerson'] ?? null,
                'communication_message' => $message,
                'created_by' => $userId,
            ]);
        }
    }

    /** A customer with the names the order page's picker reads. */
    private function pickerRow(Customer $customer): array
    {
        return [...$customer->toArray(), 'mobile' => $customer->phone, 'area' => $customer->address,
            'cityId' => is_numeric($customer->city) ? (int) $customer->city : null];
    }
}
