<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** For pages opened by a secret link: keeps them out of search results, caches and other sites' logs. */
class PrivateLink
{
    public const HEADERS = ['X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store, private'];

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        foreach (self::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
