<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Settings\ChangeLog;
use App\Services\Tenancy\StoreContext;
use App\Support\BusinessDay;
use App\Support\PaginationService;
use App\Support\WholeList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Settings > Change Log: read only. The entries are written by ChangeLog, and nothing here changes or removes one. */
class ChangeLogController extends Controller
{
    private const LIST_COLUMNS = ['id', 'store_id', 'user_name', 'action', 'subject', 'record_id', 'label', 'amount', 'field_changes', 'ip_address', 'source', 'created_at'];

    /** Columns of the page that can be searched and filtered as text. */
    private const TEXTS = ['user_name' => 'user_name', 'label' => 'label', 'changes' => 'field_changes', 'amount' => 'amount', 'ip_address' => 'ip_address'];

    public function index(Request $request, PaginationService $pages): JsonResponse
    {
        $given = $request->validate([
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'user_id' => 'nullable|integer', 'search' => 'nullable|string|max:100',
            'field' => 'nullable|string|max:30', 'column_filters' => 'nullable|json',
            'action' => ['nullable', Rule::in(array_keys(ChangeLog::ACTIONS))], 'subject' => ['nullable', Rule::in(array_keys(ChangeLog::subjects()))],
        ]);
        // Inside the store the page is open for: the model's own store limit does that.
        $query = AuditLog::query()->select(self::LIST_COLUMNS)->selectRaw('document IS NOT NULL as has_document')
            ->when($given['from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', BusinessDay::start($from)))
            ->when($given['to'] ?? null, fn ($q, $to) => $q->where('created_at', '<=', BusinessDay::end($to)))
            ->when($given['search'] ?? null, fn ($q, $text) => $q->where(function ($any) use ($given, $text) {
                foreach (isset($given['field']) ? [$given['field']] : ['label', 'user_name', 'changes'] as $column) {
                    $any->orWhere(fn ($one) => $this->narrow($one, $column, 'contains', $text));
                }
            }));
        foreach (['user_id', 'action', 'subject'] as $column) {
            $query->when($given[$column] ?? null, fn ($q, $value) => $q->where($column, $value));
        }
        foreach (json_decode($given['column_filters'] ?? '[]', true) as $filter) {
            $this->narrow($query, (string) ($filter['field'] ?? ''), (string) ($filter['operator'] ?? 'contains'), trim((string) ($filter['value'] ?? '')));
        }
        if ($request->boolean('all')) {
            [$rows, $whole] = WholeList::read($query, $request, ['id' => 'desc']);
            $result = ['success' => true, 'data' => $rows->all(), ...$whole];
        } else {
            $result = $pages->paginate($query, 'audit_logs', $request);
        }
        $stores = app(StoreContext::class)->available($request->user())->pluck('name', 'id');
        $result['data'] = array_map(fn (AuditLog $entry) => $this->present($entry, $stores->get($entry->getAttribute('store_id'))), $result['data']);

        return response()->json($result);
    }

    /** One entry with the copy of the document as it was. */
    public function show(Request $request, int $id): JsonResponse
    {
        $entry = AuditLog::query()->findOrFail($id);
        $store = app(StoreContext::class)->available($request->user())->find($entry->getAttribute('store_id'));

        return response()->json(['success' => true, 'data' => [...$this->present($entry, $store?->name), 'document' => $entry->getAttribute('document')]]);
    }

    /** What the list can be narrowed to. */
    public function options(): JsonResponse
    {
        $choices = fn (array $names) => array_map(fn ($value, $label) => ['value' => $value, 'label' => $label], array_keys($names), $names);
        $subjects = ChangeLog::subjects();
        asort($subjects);
        $users = AuditLog::query()->whereNotNull('user_id')->groupBy('user_id')->selectRaw('user_id, MAX(user_name) as user_name')->pluck('user_name', 'user_id')->sort()->all();

        return response()->json(['success' => true, 'data' => ['actions' => $choices(ChangeLog::ACTIONS), 'subjects' => $choices($subjects), 'users' => $choices($users)]]);
    }

    /** One column filter of the page. A column it does not know is left to the page. */
    private function narrow(Builder $query, string $column, string $operator, string $value): void
    {
        $blank = in_array($operator, ['blank', 'not_blank'], true);
        $not = in_array($operator, ['not_contains', 'not_equal'], true);
        if ($operator === 'equals' || (! $blank && $value === '')) {
            return; // "equals" asks for the rows of one Group By group, and PaginationService answers that.
        }
        $names = match ($column) {
            'action' => ChangeLog::ACTIONS, 'subject' => ChangeLog::subjects(), 'source' => ChangeLog::SOURCES, default => null
        };
        if ($names && ! $blank) {
            $wanted = mb_strtolower($value);
            $found = array_keys(array_filter($names, fn (string $name) => match ($operator) {
                'equal', 'not_equal' => mb_strtolower($name) === $wanted,
                'begins_with' => str_starts_with(mb_strtolower($name), $wanted),
                'ends_with' => str_ends_with(mb_strtolower($name), $wanted),
                default => str_contains(mb_strtolower($name), $wanted),
            }));
            $query->whereIn($column, $found, 'and', $not);

            return;
        }
        if (! $real = self::TEXTS[$column] ?? null) {
            return;
        }
        if ($blank) {
            $operator === 'blank' ? $query->whereNull($real) : $query->whereNotNull($real);

            return;
        }
        if ($real === 'field_changes') {
            // Kept as JSON, so the words are looked for the way they are written there, anywhere in it.
            [$value, $operator] = [trim((string) json_encode($value), '"'), $not ? 'not_contains' : 'contains'];
        }
        $like = addcslashes($value, '%_\\');
        $pattern = match ($operator) {
            'equal', 'not_equal' => $like, 'begins_with' => "$like%", 'ends_with' => "%$like", default => "%$like%"
        };
        // Without a value it is not equal to anything either.
        $not ? $query->where(fn ($q) => $q->whereNull($real)->orWhere($real, 'not like', $pattern)) : $query->where($real, 'like', $pattern);
    }

    private function present(AuditLog $entry, ?string $store): array
    {
        $row = $entry->only(['id', 'user_name', 'action', 'subject', 'label', 'amount', 'ip_address', 'source']);

        return [...$row, 'at' => $entry->created_at->toIso8601String(), 'store_name' => $store, 'action_name' => ChangeLog::ACTIONS[$row['action']] ?? $row['action'],
            'subject_name' => ChangeLog::subjects()[$row['subject']] ?? $row['subject'], 'source_name' => ChangeLog::SOURCES[$row['source']] ?? $row['source'], 'changes' => $entry->getAttribute('field_changes') ?? [],
            'has_document' => (bool) ($entry->getAttribute('has_document') ?? $entry->getAttribute('document'))];
    }
}
