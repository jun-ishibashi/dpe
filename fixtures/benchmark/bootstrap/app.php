<?php

use Dpe\Fixture\Discovered\RouteMarker;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['fixture.marker' => RouteMarker::class]);
        $middleware->appendToGroup('fixture.review', [RouteMarker::class]);
        $middleware->group('fixture.outer', ['fixture.inner']);
        $middleware->group('fixture.inner', ['fixture.marker']);
    })
    ->create();
