<?php

namespace Modules\PosSync\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Modules\PosSync\Services\PosSaleWriter;
use Modules\PosSync\Services\SyncResponse;
use Illuminate\Http\Request;

/**
 * PUT /sales  {items: [...]}  (max 50)
 *
 * POS sales of the calling client become store orders with order_from 'pos'
 * (no stock change, no commission). See Modules\PosSync\Services\PosSaleWriter for
 * the item format. Results per item: {ref, ok, created, ecom_id, code,
 * skipped_lines} or {ref, ok: false, error: {code: invalid|no_store_products|write_failed}}.
 */
class PosSaleController extends Controller
{
    public const MAX_BATCH = 50;

    public function upsert(Request $request)
    {
        $items = $request->input('items');
        if (!is_array($items) || $items === [] || count($items) > self::MAX_BATCH || !array_is_list($items)) {
            return SyncResponse::error(422, 'invalid', 'items must be a list of 1 to ' . self::MAX_BATCH . ' sales.');
        }

        $writer = new PosSaleWriter($request->attributes->get('sync_scope'));
        $results = array_map(
            fn ($item) => is_array($item) ? $writer->upsert($item) : ['ref' => null, 'ok' => false, 'error' => ['code' => 'invalid', 'message' => 'item must be an object']],
            $items
        );

        return SyncResponse::ok(['results' => $results]);
    }

    /** POST /sales/cancel {refs: ["sale:12", ...]}  (max 200): the POS sales were deleted. */
    public function cancel(Request $request)
    {
        $refs = $request->input('refs');
        if (!is_array($refs) || $refs === [] || count($refs) > 200 || !array_is_list($refs)) {
            return SyncResponse::error(422, 'invalid', 'refs must be a list of 1 to 200 sale references.');
        }

        $writer = new PosSaleWriter($request->attributes->get('sync_scope'));
        $results = array_map(
            fn ($ref) => is_scalar($ref) && (string) $ref !== '' ? $writer->cancel(mb_substr((string) $ref, 0, 100)) : ['ref' => null, 'ok' => false, 'error' => ['code' => 'invalid', 'message' => 'ref must be a string']],
            $refs
        );

        return SyncResponse::ok(['results' => $results]);
    }
}
