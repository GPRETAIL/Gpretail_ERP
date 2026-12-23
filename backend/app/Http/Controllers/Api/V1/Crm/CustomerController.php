<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\StoreCustomerRequest;
use App\Models\Customer;
use App\Models\CustomerOrder;
use App\Models\LoyaltyTransaction;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Services\Crm\CustomerAnalyser;
use App\Services\Crm\LoyaltyLedger;
use App\Services\Crm\LoyaltyTiers;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use App\Support\GroupAggregationService;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function __construct(
        private readonly PaginationService $paginationService,
        private readonly GroupAggregationService $groupAggregationService,
    ) {}

    public function dashboardSummary(Request $request)
    {
        return response()->json([
            'success' => true,
            'data' => [
                'totalCustomers' => Cache::remember(StoreQuery::cacheKey('summary_cust_count'), 60, fn () => Customer::count()),
                'activeCustomers' => Cache::remember(StoreQuery::cacheKey('summary_cust_active_count'), 60, fn () => Customer::where('is_active', true)->count()),
                'newCustomersMonth' => Customer::whereMonth('created_at', now()->month)->count(),
                'totalLoyaltyPoints' => Customer::sum('loyalty_points'),
                'totalCreditBalance' => Customer::sum('current_balance'),
            ],
        ]);
    }

    private function filteredQuery(Request $request)
    {
        $query = Customer::query();
        if (! $request->boolean('includeInactive')) {
            $query->where('is_active', true);
        }

        // 1. FULLTEXT / Indexed Search
        if ($request->filled('search')) {
            $s = trim($request->input('search'));
            $field = $request->input('field');

            if ($field && in_array($field, ['name', 'code', 'phone', 'email'])) {
                $query->where($field, 'like', "%{$s}%");
            } else {
                $cleaned = preg_replace('/[+\-><()~*\"@]+/', ' ', $s);
                $terms = array_filter(explode(' ', trim($cleaned)));

                if (! empty($terms) && strlen($s) >= 3) {
                    $booleanQuery = '+'.implode('* +', $terms).'*';
                    $query->whereRaw('MATCH(name, code, phone, email) AGAINST(? IN BOOLEAN MODE)', [$booleanQuery]);
                } else {
                    $query->where(function ($q) use ($s) {
                        $q->where('name', 'like', "{$s}%")
                            ->orWhere('phone', 'like', "{$s}%")
                            ->orWhere('code', 'like', "{$s}%")
                            ->orWhere('email', 'like', "{$s}%");
                    });
                }
            }
        }

        // 2. Column filters
        if ($request->filled('column_filters')) {
            $filters = json_decode($request->input('column_filters'), true) ?? [];
            $allowed = ['code', 'name', 'phone', 'email', 'is_active'];
            foreach ($filters as $filter) {
                $col = $filter['field'] ?? null;
                $op = $filter['operator'] ?? 'contains';
                $val = $filter['value'] ?? '';
                if (! $col || ! in_array($col, $allowed)) {
                    continue;
                }
                match ($op) {
                    'equals' => $query->where($col, $val),
                    'not_equals' => $query->where($col, '!=', $val),
                    'starts' => $query->where($col, 'like', "{$val}%"),
                    'ends' => $query->where($col, 'like', "%{$val}"),
                    'blank' => $query->where(fn ($q) => $q->whereNull($col)->orWhere($col, '')),
                    'not_blank' => $query->whereNotNull($col)->where($col, '!=', ''),
                    default => $query->where($col, 'like', "%{$val}%"),
                };
            }
        }

        return $query;
    }

    public function groupedSummary(Request $request)
    {
        $result = $this->groupAggregationService->summarize($this->filteredQuery($request), 'customers', $request);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    public function index(Request $request)
    {
        $query = $this->filteredQuery($request);

        // ?all=true — for dropdowns & export
        if ($request->boolean('all') || in_array($request->input('limit'), ['500', '1000', 500, 1000])) {
            [$items, $whole] = WholeList::read($query, $request, ['name' => 'asc']);

            return response()->json(['success' => true, 'data' => $items, ...$whole]);
        }

        // 3. Adaptive Server-Side Pagination
        $result = $this->paginationService->paginate($query, 'customers', $request, [
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'phone', 'email', 'created_at'],
        ]);

        return response()->json($result);
    }

    public function show($id)
    {
        $customer = Customer::with(['orders', 'loyaltyTransactions'])->findOrFail($id);

        return response()->json(['success' => true, 'data' => $customer]);
    }

    public function store(StoreCustomerRequest $request)
    {
        $data = $this->mapCustomerPayload($request);
        // A blank code becomes CUST<id> (NumbersCodeFromId), the same on the cloud and on-prem.

        $customer = Customer::create($data);
        Cache::forget(StoreQuery::cacheKey('customers_total_unfiltered_count'));

        return response()->json([
            'success' => true,
            'message' => 'Customer created successfully',
            'data' => $customer,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $customer = Customer::findOrFail($id);
        $customer->update($this->mapCustomerPayload($request));

        return response()->json([
            'success' => true,
            'message' => 'Customer updated successfully',
            'data' => $customer,
        ]);
    }

    public function destroy($id)
    {
        $customer = Customer::findOrFail($id);
        $customer->delete();
        Cache::forget(StoreQuery::cacheKey('customers_total_unfiltered_count'));

        return response()->json([
            'success' => true,
            'message' => 'Customer deleted successfully',
        ]);
    }

    /**
     * Maps the real CrmCustomerForm.jsx camelCase payload onto the
     * customers table's snake_case columns. Only keys the client actually
     * sent are included, so update() never blanks out a field the form
     * simply didn't touch (important for the boolean flags in particular -
     * $request->boolean() on a missing key returns false, which would
     * otherwise silently flip e.g. "married" back to false on every
     * partial save).
     */
    private function mapCustomerPayload(Request $request): array
    {
        $data = array_filter([
            'name' => $request->input('name'),
            'code' => $request->input('code'),
            'phone' => $request->input('mobileNo') ?? $request->input('phone'),
            'email' => $request->input('emailId') ?? $request->input('email'),
            'address' => $request->input('address'),
            'city' => $request->input('cityId') ?? $request->input('city'),
            'state' => $request->input('state'),
            'pincode' => $request->input('pinCode') ?? $request->input('pincode'),
            'gstin' => $request->input('gstNo') ?? $request->input('gstin'),
            'credit_limit' => $request->input('creditLimit') ?? $request->input('credit_limit'),
            'customer_type' => $request->input('customerType'),
            'customer_category_id' => $request->input('customerCategoryId'),
            'billing_name' => $request->input('billingName'),
            'gender' => $request->input('gender'),
            'date_of_birth' => $request->input('dateOfBirth'),
            'marriage_date' => $request->input('marriageDate'),
            'kids_boy' => $request->input('kidsBoy'),
            'kids_girl' => $request->input('kidsGirl'),
            'loyalty_card_number' => $request->input('loyaltyCardNumber'),
            'supply_type' => $request->input('supplyType'),
            'tan_pan' => $request->input('tanPan'),
            'credit_days' => $request->input('creditDays'),
            'credit_amount' => $request->input('creditAmount'),
            'district_id' => $request->input('districtId'),
            'state_id' => $request->input('stateId'),
            'country_id' => $request->input('countryId'),
            'registering_at_id' => $request->input('registeringAtId'),
            'approved_by_id' => $request->input('approvedById'),
            'bank_account_name' => $request->input('bankAccountName'),
            'account_no_ifsc' => $request->input('accountNoIfsc'),
        ], fn ($v) => $v !== null);

        foreach ([
            'married' => 'married',
            'disableLoyalty' => 'disable_loyalty',
            'supportCredit' => 'support_credit',
        ] as $inputKey => $column) {
            if ($request->has($inputKey)) {
                $data[$column] = $request->boolean($inputKey);
            }
        }

        if ($request->has('active')) {
            $data['is_active'] = $request->boolean('active');
        } elseif ($request->has('is_active')) {
            $data['is_active'] = $request->boolean('is_active');
        }

        return $data;
    }

    public function bulk(Request $request)
    {
        // UploadImportButton posts the row array as the raw JSON body
        // (not wrapped in {rows: [...]}) - $request->input('rows') only
        // ever finds a "rows" key, so it's always empty for that shape.
        $rows = $request->input('rows') ?? $request->all();

        $created = DB::transaction(function () use ($rows) {
            $count = 0;
            foreach ($rows as $row) {
                $name = $row['name'] ?? null;
                if (! $name) {
                    continue;
                }

                Customer::create(array_filter([
                    'name' => $name,
                    'code' => $row['code'] ?? null, // Blank: CUST<id> (NumbersCodeFromId).
                    'phone' => $row['mobile_no'] ?? $row['mobileNo'] ?? $row['phone'] ?? null,
                    'email' => $row['email_id'] ?? $row['emailId'] ?? $row['email'] ?? null,
                    'address' => $row['address'] ?? null,
                    'city' => $row['city_id'] ?? $row['cityId'] ?? $row['city'] ?? null,
                    'state' => $row['state'] ?? null,
                    'gstin' => $row['gst_no'] ?? $row['gstNo'] ?? $row['gstin'] ?? null,
                    'customer_type' => $row['customer_type'] ?? null,
                    'billing_name' => $row['billing_name'] ?? null,
                    'pincode' => $row['pin_code'] ?? null,
                    'is_active' => true,
                ], fn ($v) => $v !== null));
                $count++;
            }

            return $count;
        });

        Cache::forget(StoreQuery::cacheKey('customers_total_unfiltered_count'));

        return response()->json([
            'success' => true,
            'message' => "{$created} customer(s) imported successfully",
            'data' => ['imported' => $created],
        ], 201);
    }

    /**
     * Customer 360: replicates CI4's customerview.php rollup - order
     * history/highlights sourced from PosSale + CustomerOrder, loyalty
     * figures from LoyaltyTransaction + the running customers.loyalty_points
     * balance.
     */
    public function profile(Request $request, $id)
    {
        $customer = Customer::findOrFail($id);

        // As on the CRM Analyser: cancelled bills do not count and refunds are taken off.
        $sales = PosSale::where('customer_id', $id)->whereNotIn('status', CustomerAnalyser::NOT_SALES)->orderByDesc('sale_date');
        $ordersCount = $sales->count();
        $lifetimeSpend = (float) (clone $sales)->sum('grand_total') - app(CustomerAnalyser::class)->refunded((int) $id);
        $averageAmount = $ordersCount > 0 ? $lifetimeSpend / $ordersCount : 0;
        $lastVisit = (clone $sales)->value('sale_date');

        // Days between visits; several bills on one shop day are one visit.
        $visits = (clone $sales)->reorder()->selectRaw('MIN(sale_date) as first_visit, MAX(sale_date) as last_visit, COUNT(DISTINCT '.BusinessDay::dateSql('sale_date').') as visit_days')->toBase()->first();
        $averageVisitGapDays = app(CustomerAnalyser::class)->usualGap($visits);

        // The balance is kept exact by LoyaltyLedger (earned, redeemed, taken back, expired).
        $availablePoints = (int) Customer::whereKey($id)->value('loyalty_points');
        $redeemedPoints = (int) LoyaltyTransaction::where('customer_id', $id)
            ->where('type', 'REDEEM')
            ->sum('points');
        $redeemedCount = LoyaltyTransaction::where('customer_id', $id)->where('type', 'REDEEM')->count();
        $lastRedemption = LoyaltyTransaction::where('customer_id', $id)->where('type', 'REDEEM')
            ->orderByDesc('created_at')->value('created_at');

        $orderHistory = PosSale::where('customer_id', $id)
            ->with('items.product')
            ->orderByDesc('sale_date')
            ->limit(50)
            ->get(['id', 'invoice_no', 'sale_date', 'total_items', 'subtotal', 'discount_amount', 'tax_amount', 'grand_total', 'status', 'payment_mode'])
            ->each->setAppends(['bill_no']); // the other added fields load more records for every bill

        $customerOrders = CustomerOrder::where('customer_id', $id)
            ->orderByDesc('order_date')
            ->limit(50)
            ->get(['id', 'order_no', 'order_date', 'total_amount', 'status']);

        $returns = PosReturn::where('customer_id', $id)
            ->orderByDesc('return_date')
            ->limit(50)
            ->get(['id', 'return_no', 'return_date', 'total_refund', 'status']);

        $loyaltyTransactions = LoyaltyTransaction::where('customer_id', $id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'customer' => $customer,
                'highlights' => [
                    'ordersCount' => $ordersCount,
                    'averageAmount' => round($averageAmount, 2),
                    'lifetimeSpend' => round($lifetimeSpend, 2),
                    'lastVisit' => $lastVisit,
                    'averageVisitGapDays' => $averageVisitGapDays,
                ],
                'loyalty' => [
                    'availablePoints' => $availablePoints,
                    'tier' => app(LoyaltyTiers::class)->forCustomer((int) $customer->store_id, $customer),
                    'expiringPoints' => app(LoyaltyLedger::class)->expiring($customer, 3),
                    'lifetimePoints' => (int) LoyaltyTransaction::where('customer_id', $id)->whereIn('type', ['EARN', 'BONUS'])->sum('points'),
                    'redeemedPoints' => $redeemedPoints,
                    'redemptionCount' => $redeemedCount,
                    'lastRedemption' => $lastRedemption,
                ],
                'orderHistory' => $orderHistory,
                'customerOrders' => $customerOrders,
                'returns' => $returns,
                'loyaltyTransactions' => $loyaltyTransactions,
            ],
        ]);
    }
}
