<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Restricts an API route group to the given user types, e.g.
 * ->middleware('api_user_type:seller') or 'api_user_type:delivery_boy'.
 *
 * Security (SEC-12/SEC-14/SEC-22 root cause): the v2/seller and
 * v2/delivery-boy groups only required auth:sanctum, so a customer token
 * could call seller and delivery endpoints. Banned users are refused too.
 */
class EnsureApiUserType
{
    public function handle(Request $request, Closure $next, string ...$types)
    {
        $user = $request->user();

        if (!$user || !in_array($user->user_type, $types, true) || $user->banned) {
            return response()->json([
                'result' => false,
                'success' => false,
                'message' => translate('You are not authorized to access this resource'),
            ], 403);
        }

        return $next($request);
    }
}
