<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Gst\Gstr1Builder;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** GST returns for the selected store's GSTIN. Read like the books: managers and accountants (accounts.view). */
class GstReturnController extends Controller
{
    public function gstr1(Request $request, Gstr1Builder $builder): JsonResponse
    {
        $request->validate(['month' => 'nullable|date_format:Y-m']);
        $storeId = (int) $request->attributes->get('store_context_id');
        if (! $storeId) {
            throw ValidationException::withMessages(['store' => 'Select a store first; GSTR-1 is filed for each store\'s GSTIN.']);
        }
        // Default: last month, the one being filed.
        $month = $request->input('month') ?: Carbon::now(config('app.business_timezone'))->subMonthNoOverflow()->format('Y-m');

        return response()->json(['success' => true, 'data' => $builder->build($storeId, $month)]);
    }
}
