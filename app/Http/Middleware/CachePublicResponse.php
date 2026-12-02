<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CachePublicResponse
{
    public function handle(Request $request, Closure $next, int $maxAge = 30, int $sMaxAge = 120): Response
    {
        $response = $next($request);

        if ($request->isMethod('GET') && $response->getStatusCode() === 200) {
            $response->headers->set(
                'Cache-Control',
                "public, max-age={$maxAge}, s-maxage={$sMaxAge}, stale-while-revalidate=300",
            );
        }

        return $response;
    }
}
