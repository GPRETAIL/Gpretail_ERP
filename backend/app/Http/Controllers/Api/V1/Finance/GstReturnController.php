<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Gst\Gstr1Builder;
use App\Services\Gst\Gstr3bBuilder;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** GST returns for the selected store's GSTIN. Read like the books: managers and accountants (accounts.view). */
class GstReturnController extends Controller
{
    public function gstr1(Request $request, Gstr1Builder $builder): JsonResponse
    {
        [$storeId, $month] = $this->period($request, 'GSTR-1');

        return response()->json(['success' => true, 'data' => $builder->build($storeId, $month)]);
    }

    public function gstr3b(Request $request, Gstr3bBuilder $builder): JsonResponse
    {
        [$storeId, $month] = $this->period($request, 'GSTR-3B');

        return response()->json(['success' => true, 'data' => $builder->build($storeId, $month)]);
    }

    /** [store, month]: the selected store and the month asked for, by default last month (the one being filed). */
    private function period(Request $request, string $return): array
    {
        $request->validate(['month' => 'nullable|date_format:Y-m']);
        $storeId = (int) $request->attributes->get('store_context_id');
        if (! $storeId) {
            throw ValidationException::withMessages(['store' => "Select a store first; {$return} is filed for each store's GSTIN."]);
        }

        return [$storeId, $request->input('month') ?: Carbon::now(config('app.business_timezone'))->subMonthNoOverflow()->format('Y-m')];
    }
}
