<?php

namespace App\Http\Middleware;

use Closure;

class IsAppUserUnbanned
{
    /**
     * Security (SEC-36): applied to the whole `api` middleware group (it used
     * to wrap only part of routes/api.php, so banned users kept working
     * tokens for carts, payments, seller and delivery endpoints). Resolves the
     * bearer-token user itself and does nothing for guests.
     */
    public function handle($request, Closure $next)
    {
        $user = auth('sanctum')->user();

        if ($user && $user->banned == 1) {
            $token = $user->currentAccessToken();
            if ($token && method_exists($token, 'delete')) {
                $token->delete();
            }

            return response()->json([
                'result' => false,
                'status' => 'banned',
                'message' => translate('user is banned')
            ], 403);
        }

        return $next($request);
    }
}
