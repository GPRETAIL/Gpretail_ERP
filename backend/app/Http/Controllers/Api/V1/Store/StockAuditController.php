<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Models\PhysicalStock;
use App\Models\PhysicalStockCount;
use App\Models\Store;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockAuditService;
use App\Services\Tenancy\BusinessPermissions;
use App\Services\Tenancy\StoreQuery;
use App\Support\WholeList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Store > Physical Stock Audit. The rules live in StockAuditService; this decides who sees and may do what. */
class StockAuditController extends Controller
{
    public function __construct(private readonly StockAuditService $audits) {}

    public function index(Request $request): JsonResponse
    {
        [$rows, $whole] = WholeList::read(PhysicalStock::with(['creator:id,name', 'approver:id,name', 'store:id,name'])
            ->withCount(['items as counted_lines' => fn ($q) => $q->where('recount', false)->where('not_counted', false)])
            ->withCount(['items as different_lines' => fn ($q) => $q->where('difference_qty', '<>', 0)])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status'))), $request, ['id' => 'desc']);
        $hide = [];
        foreach ($rows as $row) {
            $hide[$row->store_id] ??= ! $this->audits->canApprove($request->user(), (int) $row->store_id);
            if ($row->blind && $hide[$row->store_id]) {
                $row->makeHidden('different_lines');
            }
        }

        return response()->json(['success' => true, 'data' => $rows, ...$whole]);
    }

    /** What a new audit can cover, and this store's own rules. */
    public function options(Request $request): JsonResponse
    {
        $storeId = $this->selectedStore($request);

        return response()->json(['success' => true, 'data' => [
            'brands' => StoreQuery::table('brands')->orderBy('name')->get(['id', 'name']),
            'categories' => StoreQuery::table('categories')->orderBy('name')->get(['id', 'name']),
            'sections' => StoreQuery::table('products')->whereNotNull('section')->where('section', '<>', '')->distinct()->orderBy('section')->pluck('section'),
            'settings' => $this->audits->settings($storeId),
            'can_approve' => $this->audits->canApprove($request->user(), $storeId),
        ]]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $storeId = $this->selectedStore($request);
        $data = $request->validate([
            'approve_role' => ['required', Rule::in(['supervisor', 'manager', 'admin'])],
            'reason_required' => ['required', 'boolean'], 'blind' => ['required', 'boolean'], 'uncounted' => ['required', Rule::in(['keep', 'zero'])],
        ]);
        Store::findOrFail($storeId)->update(['stock_audit_settings' => $data]);

        return response()->json(['success' => true, 'message' => 'Stock audit rules saved.', 'data' => $this->audits->settings($storeId)]);
    }

    public function store(Request $request): JsonResponse
    {
        $storeId = $this->selectedStore($request);
        $data = $request->validate([
            'scope_type' => ['required', Rule::in(StockAuditService::SCOPES)], 'scope_ids' => ['required_unless:scope_type,store', 'array', 'max:200'], 'scope_ids.*' => ['required', 'max:100'],
            'blind' => ['boolean'], 'notes' => ['nullable', 'string', 'max:1000'],
        ], ['scope_ids.required_unless' => 'Choose what to count.']);
        $scope = $data['scope_type'] === 'store' ? null : $this->scope($data['scope_type'], $data['scope_ids']);
        $audit = DB::transaction(fn () => PhysicalStock::create([
            'store_id' => $storeId, 'audit_no' => DocumentNumberService::resolve($request, $storeId, 'AUD'), 'audit_date' => now(config('app.business_timezone'))->toDateString(),
            'status' => 'in_progress', 'scope' => $scope, 'blind' => $data['blind'] ?? $this->audits->settings($storeId)['blind'], 'notes' => $data['notes'] ?? null,
            'created_by' => $request->user()->id,
        ]));

        return response()->json(['success' => true, 'message' => "{$audit->audit_no} started.", 'data' => $audit], 201);
    }

    /** @return array{type: string, ids: list<int|string>, label: string} */
    private function scope(string $type, array $ids): array
    {
        if ($type === 'section') {
            $found = StoreQuery::table('products')->whereIn('section', $ids)->distinct()->pluck('section');
        } else {
            $found = StoreQuery::table($type === 'brand' ? 'brands' : 'categories')->whereIn('id', $ids)->pluck('name', 'id');
        }
        if ($found->isEmpty()) {
            throw ValidationException::withMessages(['scope_ids' => 'Choose what to count.']);
        }

        return ['type' => $type, 'ids' => $type === 'section' ? $found->values()->all() : $found->keys()->all(), 'label' => $found->values()->implode(', ')];
    }

    /** Progress for the counting screen; it asks again every few seconds, so it stays small. */
    public function show(Request $request, int $id): JsonResponse
    {
        $audit = PhysicalStock::with(['creator:id,name', 'approver:id,name', 'store:id,name'])->findOrFail($id);
        $approver = $this->audits->canApprove($request->user(), (int) $audit->store_id);
        $counts = PhysicalStockCount::where('physical_stock_id', $audit->id)->whereNull('voided_at');
        $open = $audit->status === 'in_progress';

        return response()->json(['success' => true, 'data' => [
            ...$audit->toArray(), 'can_approve' => $approver, 'settings' => $this->audits->settings((int) $audit->store_id),
            'expected_lines' => in_array($audit->status, ['in_progress', 'review'], true) ? $this->audits->expected($audit)->count() : null,
            'counted_lines' => $audit->items()->where('recount', false)->where('not_counted', false)->count(),
            'counted_pieces' => (float) (clone $counts)->sum('quantity'),
            'counters' => (clone $counts)->join('users as u', 'u.id', '=', 'physical_stock_counts.counted_by')->groupBy('u.id', 'u.name')->orderBy('u.name')
                ->selectRaw('u.name, SUM(physical_stock_counts.quantity) as pieces')->get()->map(fn ($row) => ['name' => $row->name, 'pieces' => (float) $row->pieces]),
            'recount' => $open ? $audit->items()->where('recount', true)->where('decision', 'again')->with(['product:id,name,code', 'variant.size:id,name'])->limit(200)->get()
                ->map(fn ($item) => ['product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'name' => $item->product?->name, 'code' => $item->product?->code, 'size' => $item->variant?->size?->name]) : [],
            'recent' => $open ? (clone $counts)->where('counted_by', $request->user()->id)->with(['item.product:id,name,code', 'item.variant.size:id,name'])->latest('id')->limit(15)->get()
                ->map(fn ($count) => $this->counted($audit, $count)) : [],
        ]]);
    }

    public function lines(Request $request, int $id): JsonResponse
    {
        $audit = PhysicalStock::findOrFail($id);
        $this->mustApprove($request, $audit, 'Only an approver sees the differences.', $audit->blind);
        $costs = app(BusinessPermissions::class)->allows($request->user(), 'costs.view');
        $lines = $this->audits->lines($audit);

        return response()->json(['success' => true, 'data' => $costs ? $lines : $lines->map(fn ($line) => array_diff_key($line, ['value' => 1])), 'shows_value' => $costs]);
    }

    public function count(Request $request, int $id): JsonResponse
    {
        $audit = PhysicalStock::findOrFail($id);
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:100'], 'product_id' => ['nullable', 'integer'], 'variant_id' => ['nullable', 'integer'],
            'quantity' => ['nullable', 'numeric', 'min:0', 'max:100000'], 'client_key' => ['required', 'uuid'],
        ]);
        $result = $this->audits->count($audit, $data, $request->user()->id, $this->replay($request));
        $request->merge(['_audit' => $result['replay']]);
        $result['count']->load(['item.product:id,name,code', 'item.variant.size:id,name']);

        return response()->json(['success' => true, 'data' => $this->counted($audit, $result['count']), 'warning' => $result['warning']]);
    }

    public function undo(Request $request, int $id, int $countId): JsonResponse
    {
        $audit = PhysicalStock::findOrFail($id);
        $count = PhysicalStockCount::where('physical_stock_id', $audit->id)->findOrFail($countId);
        if ((int) $count->counted_by !== (int) $request->user()->id) {
            $this->mustApprove($request, $audit, 'You can only take back your own counts.');
        }
        $this->audits->undo($audit, $count);

        return response()->json(['success' => true, 'message' => 'Count taken back.']);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        $audit = PhysicalStock::findOrFail($id);
        if (! $audit->items()->where('recount', false)->exists()) {
            throw ValidationException::withMessages(['status' => 'Count at least one item first.']);
        }
        $this->audits->move($audit, ['in_progress'], 'review', 'This audit is not open for counting.', ['submitted_at' => now(), 'submitted_by' => $request->user()->id]);

        return response()->json(['success' => true, 'message' => 'Counting finished. The audit is ready for review.']);
    }

    /** With items: count those again. Without: open the whole audit for more counting. */
    public function recount(Request $request, int $id): JsonResponse
    {
        $audit = PhysicalStock::findOrFail($id);
        $this->mustApprove($request, $audit);
        $data = $request->validate(['items' => ['array', 'max:20000'], 'items.*' => ['integer']]);
        if (empty($data['items'])) {
            $this->audits->move($audit, ['review'], 'in_progress', 'Only an audit waiting for review can be opened again.');

            return response()->json(['success' => true, 'message' => 'Counting is open again.']);
        }
        $count = $this->audits->recount($audit, $data['items']);

        return response()->json(['success' => true, 'message' => "{$count} item(s) sent back to be counted again."]);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $audit = PhysicalStock::findOrFail($id);
        $this->mustApprove($request, $audit);
        $data = $request->validate(['items' => ['required', 'array', 'max:20000'], 'items.*' => ['integer'], 'decision' => ['present', 'nullable', Rule::in(['accept', 'skip'])]]);
        $this->audits->decide($audit, $data['items'], $data['decision']);

        return response()->json(['success' => true]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $audit = PhysicalStock::findOrFail($id);
        $this->mustApprove($request, $audit);
        $data = $request->validate(['uncounted' => ['required', Rule::in(['keep', 'zero'])], 'reason' => ['nullable', 'string', 'max:500']]);
        $result = $this->audits->approve($audit, $data['uncounted'], $data['reason'] ?? null, $request->user()->id, $this->replay($request));
        $request->merge(['_audit' => $result['replay']]);
        $message = "{$audit->audit_no} approved. Stock changed for {$result['changed']} item(s).";

        return response()->json(['success' => true, 'message' => $result['skipped'] ? "{$message} {$result['skipped']} left as they were: see their notes." : $message]);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $audit = PhysicalStock::findOrFail($id);
        $this->mustApprove($request, $audit);
        $this->audits->reverse($audit, $request->user()->id, (bool) $request->attributes->get('authenticated_sync_replay'));

        return response()->json(['success' => true, 'message' => "{$audit->audit_no} undone. The stock it changed is back."]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $audit = PhysicalStock::findOrFail($id);
        $this->mustApprove($request, $audit);
        $this->audits->move($audit, ['in_progress', 'review'], 'cancelled', 'Only an open audit can be cancelled.');

        return response()->json(['success' => true, 'message' => "{$audit->audit_no} cancelled. No stock was changed."]);
    }

    /** One count for the counting screen. System stock is left out of a blind count, whoever is counting. */
    private function counted(PhysicalStock $audit, PhysicalStockCount $count): array
    {
        $item = $count->item;

        return ['id' => $count->id, 'quantity' => (float) $count->quantity, 'name' => $item->product?->name, 'code' => $item->product?->code, 'size' => $item->variant?->size?->name,
            'counted_qty' => (float) $item->counted_qty, 'at' => $count->created_at?->toIso8601String(), ...($audit->blind ? [] : ['system_qty' => (float) $item->system_qty])];
    }

    /** What the store's other server worked out for this same write; only a signed replay may send it. */
    private function replay(Request $request): ?array
    {
        return $request->attributes->get('authenticated_sync_replay') ? ((array) $request->input('_audit') ?: null) : null;
    }

    private function mustApprove(Request $request, PhysicalStock $audit, string $message = 'This store lets a higher role approve stock audits.', bool $when = true): void
    {
        if ($when && ! $request->attributes->get('authenticated_sync_replay') && ! $this->audits->canApprove($request->user(), (int) $audit->store_id)) {
            abort(response()->json(['success' => false, 'code' => 'PERMISSION_DENIED', 'message' => $message], 403));
        }
    }

    private function selectedStore(Request $request): int
    {
        return (int) $request->attributes->get('store_context_id') ?: throw ValidationException::withMessages(['store' => 'Select a store first.']);
    }
}
