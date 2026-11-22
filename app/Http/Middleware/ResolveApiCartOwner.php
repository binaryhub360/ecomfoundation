<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Security (SEC-19/SEC-20): the public cart, coupon, shipping and
 * address-in-cart endpoints of the mobile API took "user_id" straight from
 * the request, so anyone could read or change any customer's cart, coupons
 * and shipping address. An empty "temp_user_id" also became
 * "WHERE temp_user_id IS NULL", which matches every registered user's cart.
 *
 * This middleware normalises the request before those controllers run:
 *  - user_id is replaced by the id from a valid Sanctum bearer token, or
 *    removed when the caller is not authenticated;
 *  - temp_user_id is removed when empty (guests must send their random id).
 */
class ResolveApiCartOwner
{
    public function handle(Request $request, Closure $next)
    {
        $user = auth('sanctum')->user();

        foreach ([$request->query, $request->request] as $bag) {
            $bag->remove('user_id');
            if (trim((string) $bag->get('temp_user_id')) === '') {
                $bag->remove('temp_user_id');
            }
        }
        if ($request->isJson()) {
            $json = $request->json();
            $json->remove('user_id');
            if (trim((string) $json->get('temp_user_id')) === '') {
                $json->remove('temp_user_id');
            }
        }

        if ($user) {
            $request->merge(['user_id' => $user->id]);
            $request->setUserResolver(fn () => $user);
        }

        return $next($request);
    }
}
