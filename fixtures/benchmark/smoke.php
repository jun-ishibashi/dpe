<?php
// Run only in this synthetic fixture, not an untrusted repository.
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
putenv('DPE_FIXTURE_CLASS=Dpe\Fixture\Dynamic\Service');
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
// Inspect route table and invoke closures to avoid session/encryption middleware requirements.
$kernel->bootstrap();
$expected = ['direct'=>'direct','wrapper'=>'transitive','dynamic'=>'dynamic','sideeffect'=>'sideeffect','discovered'=>'discovered'];
foreach ($expected as $route => $value) {
    $request = Illuminate\Http\Request::create('/fixture/'.$route);
    $matched = $app['router']->getRoutes()->match($request);
    $actual = ($matched->getAction('uses'))();
    if ($actual !== $value) { throw new RuntimeException("$route: unexpected value"); }
    echo "PASS $route\n";
}
try { $app['router']->getRoutes()->match(Illuminate\Http\Request::create('/fixture/disabled')); }
catch (Symfony\Component\HttpKernel\Exception\NotFoundHttpException) { echo "PASS disabled discovery\n"; exit(0); }
throw new RuntimeException('Disabled route unexpectedly registered');
