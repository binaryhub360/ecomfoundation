<?php

namespace Modules\PosSync\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Modules\PosSync\Services\StockWriter;
use Modules\PosSync\Services\SyncResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Throwable;

/**
 * PUT /stock  {as_of: ISO-8601, items: [{sku, qty}]}  (max 500 items)
 *
 * qty is the absolute POS quantity at the Web location; as_of is when the POS
 * read it. Results per item: {sku, ok, qty, previous_qty, reserved} or
 * {sku, ok: false, error: {code: invalid|unknown_sku|duplicate_sku}}.
 */
class StockController extends Controller
{
    public const MAX_BATCH = 500;

    public function update(Request $request)
    {
        $items = $request->input('items');
        if (!is_array($items) || $items === [] || count($items) > self::MAX_BATCH || !array_is_list($items)) {
            return SyncResponse::error(422, 'invalid', 'items must be a list of 1 to ' . self::MAX_BATCH . ' stock lines.');
        }

        try {
            $asOf = Carbon::parse((string) $request->input('as_of', ''));
        } catch (Throwable $e) {
            return SyncResponse::error(422, 'invalid', 'as_of must be an ISO-8601 time.');
        }
        if (!$request->filled('as_of') || $asOf->isAfter(now()->addMinutes(5))) {
            return SyncResponse::error(422, 'invalid', 'as_of must be an ISO-8601 time, not in the future.');
        }

        $results = (new StockWriter($request->attributes->get('sync_scope')))->apply($items, $asOf->setTimezone(config('app.timezone')));

        return SyncResponse::ok(['results' => $results]);
    }
}
