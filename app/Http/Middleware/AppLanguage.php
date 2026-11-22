<?php

namespace App\Http\Middleware;

use Closure;
use App;

class AppLanguage
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        // Check header request and determine localizaton
        // Security (SEC-46): every distinct header value used to create a new
        // rememberForever("translations-<value>") cache entry. Only short
        // locale codes are accepted now; anything else falls back below.
        if($request->hasHeader('App-Language') && preg_match('/^[a-zA-Z]{2,3}([_-][a-zA-Z]{2,4})?$/', (string) $request->header('App-Language'))){
            $locale = $request->header('App-Language');
        }
        elseif(env('DEFAULT_LANGUAGE') != null){
            $locale = env('DEFAULT_LANGUAGE');
        }
        else{
            $locale = 'en';
        }
    

        // set laravel localization
        App::setLocale($locale);

        // continue request
        return $next($request);
    }
}
