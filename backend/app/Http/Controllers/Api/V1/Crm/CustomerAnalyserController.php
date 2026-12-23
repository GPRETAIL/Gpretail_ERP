<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\SaveCustomerGroupRulesRequest;
use App\Models\Store;
use App\Services\Crm\CustomerAnalyser;
use App\Services\Crm\LoyaltyExpiry;
use App\Services\Tenancy\BusinessPermissions;
use App\Services\Tenancy\StoreQuery;
use App\Support\WholeList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** CRM > CRM Analyser: who buys, who is drifting away and who to call. It only reads; the group rules are the one thing saved. */
class CustomerAnalyserController extends Controller
{
    public function __construct(private readonly CustomerAnalyser $analyser) {}

    public function index(Request $request): JsonResponse
    {
        $storeId = $this->store($request);
        $rules = $this->analyser->rules($storeId);
        $groups = $this->analyser->groups($rules);
        $bought = array_sum(array_column($groups, 'count'));

        return response()->json(['success' => true, 'data' => [
            'rules' => $rules, 'defaults' => CustomerAnalyser::DEFAULTS, 'groups' => $groups, 'customers' => $bought,
            'without_bills' => max(0, StoreQuery::table('customers')->count() - $bought),
            'can_edit' => $storeId !== null && app(BusinessPermissions::class)->allows($request->user(), 'masters.write'),
        ]]);
    }

    public function customers(Request $request): JsonResponse
    {
        $data = $request->validate(['group' => ['nullable', Rule::in(array_keys(CustomerAnalyser::GROUPS))], 'inactive_days' => ['nullable', 'integer', 'min:1', 'max:3650']]);
        $rules = $this->analyser->rules($this->store($request));
        $query = $this->analyser->customers($rules);
        if (! empty($data['group'])) {
            $this->analyser->inGroup($query, $data['group'], $rules);
        }
        if (! empty($data['inactive_days'])) {
            $this->analyser->notSeenFor($query, (int) $data['inactive_days']);
        }
        [$rows, $whole] = WholeList::read($query, $request, ['spent' => 'desc']);

        return response()->json(['success' => true, 'data' => $rows->map(fn ($row) => $this->analyser->row($row))->values(), ...$whole]);
    }

    public function returning(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->analyser->returning()]);
    }

    public function celebrations(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->analyser->celebrations($this->days($request))]);
    }

    public function points(Request $request, LoyaltyExpiry $expiry): JsonResponse
    {
        $storeId = $this->store($request);
        abort_unless($storeId !== null, 422, 'Select a store first.');

        return response()->json(['success' => true, 'data' => $expiry->upcoming($storeId, $this->days($request))]);
    }

    public function saveRules(SaveCustomerGroupRulesRequest $request): JsonResponse
    {
        $storeId = $this->store($request);
        abort_unless($storeId !== null, 422, 'Select a store first.');
        Store::findOrFail($storeId)->update(['customer_group_rules' => $request->validated()]);

        return response()->json(['success' => true, 'message' => 'Group rules saved.', 'data' => $this->analyser->rules($storeId)]);
    }

    private function days(Request $request): int
    {
        return (int) ($request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']])['days'] ?? 30);
    }

    private function store(Request $request): ?int
    {
        return ((int) $request->attributes->get('store_context_id', 0)) ?: null;
    }
}
