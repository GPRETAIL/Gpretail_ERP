<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The "?all=true" reply of a list. One reply cannot hold a large shop's records, so a caller that needs every one
 * (a report, an export) adds ?batch=1 and asks again with before_id = next_before_id until that is null.
 * Batches go by id, so a record saved meanwhile neither repeats nor hides another.
 * Without ?batch the newest rows are sent up to the cap, and the reply says when that left some out.
 */
class WholeList
{
    public const CAP = 2000;

    public const BATCH = 1000;

    /** Item lines in one batch of documents: a purchase can have hundreds, and a thousand of those runs out of memory. */
    public const LINES = 3000;

    /**
     * @param  array<string, string>  $order  column => asc|desc; a batched reply names it so the caller can sort the joined rows
     * @return array{0: Collection, 1: array<string, mixed>} the rows, and the fields to add to the reply
     */
    public static function read(Builder $query, Request $request, array $order, int $cap = self::CAP): array
    {
        if ($request->boolean('batch')) {
            $key = $query->getModel()->getQualifiedKeyName();
            $before = (int) $request->input('before_id');
            $query->reorder()->when($before > 0, fn ($q) => $q->where($key, '<', $before))->orderByDesc($key)->limit(self::BATCH + 1);
            // One more than is sent, to know whether another batch follows.
            $ids = (clone $query)->toBase()->pluck($key);
            $send = self::withinLines($query, $ids->take(self::BATCH));
            $rows = $query->whereIn($key, $send)->get();

            return [$rows, [
                'total' => $rows->count(),
                'next_before_id' => $send->count() < $ids->count() ? $send->last() : null,
                'order' => $order,
            ]];
        }

        $counted = clone $query;
        foreach ($order as $column => $direction) {
            $query->orderBy($column, $direction);
        }
        $rows = $query->limit($cap)->get();
        $all = $rows->count() < $cap ? $rows->count() : $counted->toBase()->getCountForPagination();

        return [$rows, ['total' => $rows->count()] + ($all > $rows->count() ? ['capped' => true, 'total_records' => $all] : [])];
    }

    /** The first of these ids whose items add up to LINES, and always at least one; all of them when items are not sent. */
    private static function withinLines(Builder $query, Collection $ids): Collection
    {
        if ($ids->isEmpty() || ! array_key_exists('items', $query->getEagerLoads())) {
            return $ids;
        }
        $items = $query->getModel()->items();
        $counts = $items->getRelated()->newQuery()->toBase()->whereIn($items->getForeignKeyName(), $ids)
            ->groupBy($items->getForeignKeyName())->selectRaw($items->getForeignKeyName().' as id, count(*) as line_count')->pluck('line_count', 'id');
        $lines = 0;

        return $ids->takeWhile(function ($id, $index) use (&$lines, $counts) {
            $lines += (int) ($counts[$id] ?? 0);

            return $index === 0 || $lines <= self::LINES;
        });
    }

    /** Up to $cap rows of a report the server builds; notice() then tells the reply when that left some out. */
    public static function capped(Builder|QueryBuilder $query, int $cap): Collection
    {
        $rows = $query->limit($cap + 1)->get();
        if ($rows->count() > $cap) {
            request()->attributes->set('whole_list_capped', true);
        }

        return $rows->take($cap);
    }

    /** @return array<string, bool> */
    public static function notice(): array
    {
        return request()->attributes->get('whole_list_capped') ? ['capped' => true] : [];
    }
}
