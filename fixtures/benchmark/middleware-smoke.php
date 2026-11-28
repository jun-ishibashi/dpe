<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use Dpe\Fixture\Discovered\RouteMarker;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$router = $app->make('router');
if (($argv[2] ?? null) === 'legacy-kernel') {
    // Laravel's base HTTP kernel synchronizes these property definitions to its router.
    new App\Http\Kernel($app, $router);
}
$request = Request::create($argv[1] ?? '/fixture/middleware');
$route = $router->getRoutes()->match($request);

if (!in_array(RouteMarker::class, $router->gatherRouteMiddleware($route), true)) {
    throw new RuntimeException('The route alias did not resolve to the fixture middleware.');
}
$response = $app->make(RouteMarker::class)->handle($request, fn () => new Response('ok'));
if ($response->headers->get('X-Fixture-Middleware') !== 'marker') {
    throw new RuntimeException('The route middleware did not mark the response.');
}
echo "PASS middleware alias resolves and marks the response\n";
