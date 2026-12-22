<?php

namespace Modules\PosSync\Services;

use Illuminate\Http\JsonResponse;

/**
 * Response envelope of the sync API:
 *   {"data": ..., "meta": {...}, "errors": [{"code": "...", "message": "...", "ref": ...}]}
 */
final class SyncResponse
{
    public static function ok($data, array $meta = [], int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data, 'meta' => (object) $meta, 'errors' => []], $status);
    }

    public static function error(int $status, string $code, string $message, $ref = null): JsonResponse
    {
        return response()->json([
            'data' => null,
            'meta' => (object) [],
            'errors' => [array_filter(['code' => $code, 'message' => $message, 'ref' => $ref], fn ($v) => $v !== null)],
        ], $status);
    }
}
