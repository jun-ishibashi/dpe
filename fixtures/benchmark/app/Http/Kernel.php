<?php

declare(strict_types=1);

namespace App\Http;

use Dpe\Fixture\Discovered\RouteMarker;
use Illuminate\Foundation\Http\Kernel as HttpKernel;

final class Kernel extends HttpKernel
{
    protected $routeMiddleware = ['fixture.legacy-marker' => RouteMarker::class];

    protected $middlewareGroups = ['fixture.legacy' => ['fixture.legacy-marker']];
}
