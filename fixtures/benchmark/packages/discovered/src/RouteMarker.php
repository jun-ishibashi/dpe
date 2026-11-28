<?php

declare(strict_types=1);

namespace Dpe\Fixture\Discovered;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RouteMarker
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Fixture-Middleware', 'marker');
        return $response;
    }
}
