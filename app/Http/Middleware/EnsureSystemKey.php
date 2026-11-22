<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureSystemKey
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        // Security (SEC-35): constant-time comparison; an empty configured key
        // never matches. Note: this key ships inside the mobile app and is a
        // client identifier, not an access control.
        $expected = (string) config('app.system_key');
        $given = (string) $request->header('System-Key');
        if ($expected === '' || $given === '' || !hash_equals($expected, $given)) {
            return response()->json([
                'result' => false,
                'message' => 'Request not found!'
            ]);
        }

        return $next($request);
    }
}
