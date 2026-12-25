<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\StoreCustomerRequest;
use App\Models\Customer;
use App\Models\CustomerOrder;
use App\Models\Employee;
use App\Models\LoyaltyTransaction;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Services\Crm\CustomerAnalyser;
use App\Services\Crm\LoyaltyLedger;
use App\Services\Crm\LoyaltyTiers;
use App\Services\Forms\MasterFormData;
use App\Services\Hr\StaffAppAccess;
use App\Services\Masters\SafeDelete;
use App\Services\Tenancy\StoreQuery;
use App\Support\BusinessDay;
use App\Support\ColumnFilters;
use App\Support\ConfigurationNames;
use App\Support\GroupAggregationService;
use App\Support\ImportRow;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    private const FIELDS = [
        'name' => ['name'], 'code' => ['code'], 'phone' => ['mobileNo', 'phone'], 'other_number' => ['otherNumber', 'other_number'],
        'email' => ['emailId', 'email'], 'address' => ['address'], 'city' => ['cityId', 'city'], 'state' => ['state'],
        'pincode' => ['pinCode', 'pincode'], 'gstin' => ['gstNo', 'gstin'],
        // One credit limit: the alerts and dashboards read credit_limit. The form calls it Amount.
        'credit_limit' => ['creditLimit', 'credit_limit', 'creditAmount', 'credit_amount'], 'credit_days' => ['creditDays'],
        'customer_type' => ['customerType'], 'customer_category_id' => ['customerCategoryId'], 'billing_name' => ['billingName'],
        'gender' => ['gender'], 'date_of_birth' => ['dateOfBirth'], 'marriage_date' => ['marriageDate'],
        'kids_boy' => ['kidsBoy'], 'kids_girl' => ['kidsGirl'], 'loyalty_card_number' => ['loyaltyCardNumber'],
        'supply_type' => ['supplyType'], 'tan_pan' => ['tanPan'], 'district_id' => ['districtId'], 'state_id' => ['stateId'],
        'country_id' => ['countryId'], 'registering_at_id' => ['registeringAtId'], 'approved_by_id' => ['approvedById'],
        'bank_account_name' => ['bankAccountName'], 'account_no_ifsc' => ['accountNoIfsc'],
    ];

    private const CONFIGURATION_NAMES = [
        'customer_category_id' => 'customer_category_name', 'city' => 'city_name', 'district_id' => 'district_name',
        'state_id' => 'state_name', 'country_id' => 'country_name', 'registering_at_id' => 'registering_at_name',
    ];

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
        ColumnFilters::apply($query, $request->input('column_filters'), ['code', 'name', 'phone', 'email', 'is_active']);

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

            return response()->json(['success' => true, 'data' => $this->withNames($items), ...$whole]);
        }

        // 3. Adaptive Server-Side Pagination
        $result = $this->paginationService->paginate($query, 'customers', $request, [
            'default_sort' => 'name',
            'default_order' => 'asc',
            'tie_breaker' => 'id',
            'allowed_sorts' => ['id', 'name', 'code', 'phone', 'email', 'created_at'],
        ]);
        $result['data'] = $this->withNames($result['data']);

        return response()->json($result);
    }

    public function show($id)
    {
        $customer = Customer::with(['orders', 'loyaltyTransactions'])->findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->withNames([$customer])[0]]);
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

    public function update(StoreCustomerRequest $request, $id)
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
        $result = app(SafeDelete::class)->delete($customer);
        Cache::forget(StoreQuery::cacheKey('customers_total_unfiltered_count'));

        return response()->json(['success' => true, ...$result]);
    }

    /**
     * The customer form's fields and the names older callers use => their column. Only what was sent is changed, so
     * a partial save leaves the rest alone; a field that was sent empty is emptied.
     */
    private function mapCustomerPayload(Request $request): array
    {
        $data = [];
        foreach (self::FIELDS as $column => $names) {
            $sent = array_filter($names, fn (string $name) => $request->has($name));
            if ($sent) {
                $data[$column] = collect($sent)->map(fn (string $name) => $request->input($name))->first(fn ($value) => $value !== null);
            }
        }
        // These always hold a value: a blank code keeps the one there is (or gets the next number), a blank type the default.
        foreach (['name', 'code', 'customer_type'] as $column) {
            if (blank($data[$column] ?? null)) {
                unset($data[$column]);
            }
        }
        if (array_key_exists('credit_limit', $data)) {
            $data['credit_limit'] ??= 0;
        }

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

    /** City, state and the other Configuration entries are kept as their number: this adds their names. */
    private function withNames(iterable $customers): array
    {
        $rows = ConfigurationNames::fill($customers, self::CONFIGURATION_NAMES);
        $approvers = Employee::whereIn('id', collect($rows)->pluck('approved_by_id')->filter()->unique())->get(['id', 'name', 'master_details'])->keyBy('id');
        foreach ($rows as $row) {
            $row['state_name'] ??= $row['state'];
            $approver = $approvers->get($row['approved_by_id']);
            $row['approved_by_name'] = $approver ? trim($approver->name.' '.($approver->master_details['surname'] ?? '')) : null;
        }

        return $rows;
    }

    public function bulk(Request $request)
    {
        // UploadImportButton posts the row array as the raw JSON body
        // (not wrapped in {rows: [...]}) - $request->input('rows') only
        // ever finds a "rows" key, so it's always empty for that shape.
        $rows = $request->input('rows') ?? $request->all();
        $skipped = [];

        $created = DB::transaction(function () use ($rows, &$skipped) {
            $reader = new ImportRow('customers');
            // One customer per mobile number: the same file uploaded twice must not make everybody twice.
            $known = [];
            foreach (Customer::whereNotNull('phone')->toBase()->pluck('name', 'phone') as $phone => $name) {
                $known[StaffAppAccess::phoneKey((string) $phone)] = $name;
            }
            $count = 0;
            foreach (array_values(array_filter($rows, 'is_array')) as $index => $row) {
                try {
                    // The file's columns are the form's fields: mobile_no is mobileNo.
                    $fields = $reader->read(MasterFormData::normalize($row));
                    foreach ($fields as $column => $value) {
                        $fields[Str::camel($column)] = $value;
                    }
                    if (! ($fields['name'] ?? null)) {
                        $skipped[] = ['row' => $index + 2, 'message' => 'Fill in the name.'];

                        continue;
                    }
                    Validator::make($fields, (new StoreCustomerRequest)->rules())->validate();
                    $data = $this->mapCustomerPayload(new Request($fields));
                    $mobile = StaffAppAccess::phoneKey($data['phone'] ?? null);
                    if ($mobile !== '' && isset($known[$mobile])) {
                        $skipped[] = ['row' => $index + 2, 'message' => "The mobile number {$data['phone']} is already saved for {$known[$mobile]}."];

                        continue;
                    }
                    // Codes are unique over all stores, so the other customer can be one this store does not see.
                    if (($data['code'] ?? '') !== '' && Customer::withoutGlobalScopes()->where('code', $data['code'])->exists()) {
                        throw ValidationException::withMessages(['code' => "The code \"{$data['code']}\" of {$data['name']} is used by another customer. Change it or leave it blank."]);
                    }
                    Customer::create($data + ['is_active' => true]); // A blank code becomes CUST<id> (NumbersCodeFromId).
                } catch (ValidationException $e) {
                    throw ImportRow::refused($index, $e);
                }
                $count++;
                if ($mobile !== '') {
                    $known[$mobile] = $data['name'];
                }
            }

            return $count;
        });

        Cache::forget(StoreQuery::cacheKey('customers_total_unfiltered_count'));

        return response()->json([
            'success' => true,
            'message' => "{$created} customer(s) imported",
            'created' => $created,
            'data' => ['imported' => $created, 'skipped' => $skipped],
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
                'customer' => $this->withNames([$customer])[0],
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
