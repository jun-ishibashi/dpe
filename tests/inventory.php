<?php

declare(strict_types=1);

require __DIR__ . '/../src/Inventory.php';
require __DIR__ . '/../src/TextReport.php';

use Dpe\Inventory;
use Dpe\TextReport;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$fixture = __DIR__ . '/../fixtures/benchmark';
$inventory = Inventory::read($fixture);
$package = fn (string $name): array => $inventory->inspect("dpe-fixture/$name")['package'];
expect($package('discovered')['laravel_discovery']['state'] === 'eligible', 'Provider must be eligible.');
$excluded = $package('disabled')['laravel_discovery'];
expect($excluded['state'] === 'excluded', 'Provider must be excluded.');
expect($excluded['evidence'][1]['pointer'] === '/extra/laravel/dont-discover/0', 'Exclusion pointer must identify the root value.');
expect($package('tool')['declared_scope'] === ['direct-dev'], 'Tool must be a direct development dependency.');
expect($package('tool')['lock_scope'] === 'development', 'Tool must be in packages-dev.');
expect($package('tool')['declared_integration'][0]['kind'] === 'bin', 'Tool must expose a binary.');
expect($package('sideeffect')['declared_integration'][0]['kind'] === 'autoload/files', 'Autoload files must be visible.');
$edge = $package('transitive')['incoming_relations'][0];
expect($package('transitive')['declared_scope'] === ['transitive'], 'Wrapper dependency must be transitive.');
expect($edge['from'] === 'dpe-fixture/wrapper' && $edge['evidence']['kind'] === 'require', 'Incoming requirement must point to wrapper.');
expect($package('dynamic')['purpose']['status'] === 'unknown', 'Dynamic purpose must remain unknown.');
expect($package('unused')['removal_assessment'] === 'review-needed', 'Missing metadata must not clear a package for removal.');

$mini = Inventory::read(__DIR__ . '/../fixtures/laravel-mini');
$logger = $mini->inspect('monolog/monolog')['package'];
$reference = $logger['source_references'][0];
expect($reference['value'] === 'Monolog\\Logger', 'PHP import alias must resolve to the package class.');
expect($reference['file'] === 'config/dpe.php' && $reference['line'] === 6, 'Reference must point to the class expression.');
expect($logger['purpose']['status'] === 'source-inference', 'Configuration must contribute to the explanation.');
expect($logger['observed_usage'] === 'unknown', 'A static reference must not be marked as runtime usage.');
$textReport = TextReport::render($mini->inspect('monolog/monolog'));
expect(str_contains($textReport, 'config/dpe.php:6'), 'Text report must include the source location.');
expect(str_contains($textReport, 'Runtime usage: unknown'), 'Text report must retain uncertainty.');
$transitiveReport = TextReport::render($inventory->inspect('dpe-fixture/transitive'));
expect(str_contains($transitiveReport, 'Required by dpe-fixture/wrapper'), 'Text report must show the locked requester.');

$impact = Inventory::read(__DIR__ . '/../fixtures/laravel-mini', true)->impact('monolog/monolog');
expect($impact['impact']['remaining_locked_production_path']['root_package'] === 'laravel/framework', 'Report must follow another production root after removing the direct requirement.');
expect($impact['impact']['assessment'] === 'review-needed', 'A locked path must not be a safety verdict.');
expect(str_contains(Dpe\DirectRequirementImpact::render($impact), 'config/dpe.php:6'), 'Report must show an actionable source location.');
expect($mini->impact('symfony/yaml')['impact']['remaining_locked_production_path'] === null, 'Conflicts are not dependency edges.');
try {
    $mini->impact('psr/log');
    throw new LogicException('Expected rejection when a requirement is already transitive.');
} catch (RuntimeException $error) {
    expect(str_contains($error->getMessage(), 'composer.json require'), 'Unsupported change must explain the required declaration.');
}

$temp = sys_get_temp_dir() . '/dpe-test-' . bin2hex(random_bytes(10));
mkdir($temp, 0700);
try {
    $manifest = json_decode(file_get_contents("$fixture/composer.json"), true, 512, JSON_THROW_ON_ERROR);
    $manifest['extra']['laravel']['dont-discover'] = ['*'];
    file_put_contents("$temp/composer.json", json_encode($manifest, JSON_THROW_ON_ERROR));
    $lock = json_decode(file_get_contents("$fixture/composer.lock"), true, 512, JSON_THROW_ON_ERROR);
    foreach ($lock['packages'] as &$entry) {
        if ($entry['name'] === 'dpe-fixture/wrapper') {
            $entry['provide'] = ['dpe-fixture/virtual' => '1.0'];
            $entry['replace'] = ['dpe-fixture/mail' => '^1.0'];
            $entry['conflict'] = ['dpe-fixture/unused' => '<1.0'];
        } elseif ($entry['name'] === 'dpe-fixture/direct') {
            $entry['require'] = ['dpe-fixture/mail' => '^1.0', 'dpe-fixture/virtual' => '1.0'];
        }
    }
    unset($entry);
    file_put_contents("$temp/composer.lock", json_encode($lock, JSON_THROW_ON_ERROR));
    mkdir("$temp/config");
    file_put_contents("$temp/config/example.php", <<<'CONFIG'
<?php
use Dpe\Fixture\Direct as Package;
use Dpe\Fixture\Direct\Service as Named;
use Dpe\Fixture\Unused\Service as Collides;
// \Dpe\Fixture\Dynamic\Service::class
throw new RuntimeException('The analyzer must never execute config.');
return [Package\Service::class, \Dpe\Fixture\Wrapper\Service::class, Collides::class, $dynamic::class, $object->Named::class];
CONFIG);
    $manifest['autoload']['psr-4']['Dpe\\Fixture\\Unused\\'] = 'src/';
    file_put_contents("$temp/composer.json", json_encode($manifest, JSON_THROW_ON_ERROR));
    mkdir("$temp/app");
    file_put_contents("$temp/app/Consumer.php", <<<'SOURCE'
<?php
namespace App;

use Dpe\Fixture\Direct\Service as VendorService;
use Dpe\Fixture\Unused\Service as ImportOnly;

new VendorService();
VendorService::value();
\Dpe\Fixture\Wrapper\Service::class;
namespace\VendorService::class;
new $class;
$service->VendorService::class;
class Endpoint extends VendorService implements \Dpe\Fixture\Wrapper\Service
{
    public function run(#[ImportOnly] (VendorService&\Countable)|null $input, $skip = [42, 0]): VendorService|null
    {
        return $input;
    }
}
$callback = function () use ($service): VendorService { return $service; };
$arrow = fn (VendorService ...$items): ?VendorService => null;
class Container
{
    private readonly (VendorService&\Countable)|null $stored;

    public function __construct(public ?VendorService $promoted)
    {
        try {
            $value = $this->promoted instanceof VendorService;
            $check = $this->promoted instanceof $dynamic;
        } catch (VendorService|\RuntimeException) {
        }
    }
}
SOURCE);
    file_put_contents("$temp/app/Unparseable.php", "<?php return [");
    file_put_contents("$temp/config/logging.php", <<<'CONFIG'
<?php

use Dpe\Fixture\Wrapper\Service;

return [
    ['handler' => '\Dpe\Fixture\Direct\Service'],
    ['processor' => "Dpe\\Fixture\\Wrapper\\Service"],
    ['via' => Service::class],
    ['handler' => env('DPE_HANDLER', 'Dpe\Fixture\Dynamic\Service')],
    ['handler' => 'Dpe\Fixture\Dynamic' . '\Service'],
    ['label' => 'Dpe\Fixture\Dynamic\Service'],
];
CONFIG);
    $logScan = Inventory::read($temp)->scan();
    $classStrings = [];
    foreach ($logScan['packages'] as $entry) {
        foreach ($entry['source_references'] as $reference) {
            if ($reference['expression'] === 'config-class-string') {
                $classStrings[] = [$entry['name'], $reference['file'], $reference['line'], $reference['setting']];
            }
        }
    }
    expect($classStrings === [
        ['dpe-fixture/direct', 'config/logging.php', 6, 'handler'],
        ['dpe-fixture/wrapper', 'config/logging.php', 7, 'processor'],
    ], 'Supported quoted config class values must map without interpreting other strings.');
    expect(array_column($logScan['source_scan']['unresolved_config'], 'line') === [9, 10], 'Dynamic values must be reported without reading the environment.');
    $logReport = TextReport::render(Inventory::read($temp)->inspect('dpe-fixture/direct'));
    expect(str_contains($logReport, 'config/logging.php:9 (handler)'), 'Text output must report the dynamic occurrence without a package.');
    unlink("$temp/config/logging.php");
    $wildcard = Inventory::read($temp);
    $withApp = Inventory::read($temp, true);
    $appReferences = array_filter(
        $withApp->inspect('dpe-fixture/direct')['package']['source_references'],
        fn (array $ref) => $ref['kind'] === 'application-class-reference',
    );
    expect(array_column($appReferences, 'expression') === [
        'construction', 'static-access', 'extends', 'parameter-type', 'return-type', 'return-type', 'parameter-type', 'return-type',
        'property-type', 'parameter-type', 'instanceof', 'catch-type',
    ], 'Literal uses, inheritance, and callable type declarations must be attributed.');
    expect(array_column($appReferences, 'line') === [7, 8, 13, 15, 15, 20, 21, 21, 24, 26, 29, 31], 'App references must have source line evidence.');
    expect($withApp->inspect('dpe-fixture/unused')['package']['source_references'] === [], 'Imports and skipped attributes must not be reported as type evidence.');
    expect($withApp->scan()['source_scan']['application_file_count'] === 2, 'App file selection must be reported.');
    expect($withApp->scan()['source_scan']['skipped']->{'app/Unparseable.php'} === 'parse-error', 'A syntax failure must be reported without aborting.');
    expect(count($wildcard->inspect('dpe-fixture/direct')['package']['source_references']) === 1, 'Imported namespace prefix must resolve.');
    expect(count($wildcard->inspect('dpe-fixture/wrapper')['package']['source_references']) === 1, 'Fully qualified class must resolve.');
    expect($wildcard->inspect('dpe-fixture/unused')['package']['source_references'] === [], 'Ambiguous root prefix must stay unattributed.');
    expect($wildcard->inspect('dpe-fixture/dynamic')['package']['source_references'] === [], 'Comments and dynamic expressions are outside coverage.');
    $discovery = $wildcard->inspect('dpe-fixture/discovered')['package']['laravel_discovery'];
    expect($discovery['state'] === 'excluded' && $discovery['evidence'][1]['value'] === '*', 'Wildcard must exclude all declared providers.');
    $types = array_column(array_column($wildcard->inspect('dpe-fixture/wrapper')['package']['outgoing_relations'], 'evidence'), 'kind');
    expect($types === ['require', 'replace', 'provide', 'conflict'], 'Relation types must stay independent.');
    $impact = $wildcard->impact('dpe-fixture/wrapper');
    $substitutions = $impact['impact']['substitution_requirements'];
    expect(array_column($substitutions, 'target') === ['dpe-fixture/mail', 'dpe-fixture/virtual'], 'Used replace and provide declarations must be preserved.');
    expect($substitutions[0]['consumers'][0]['from'] === 'dpe-fixture/direct', 'Production requester must be identified.');
    expect($impact['impact']['remaining_locked_production_path'] === null, 'Substitution does not imply an exact-name path.');
    expect(str_contains(Dpe\DirectRequirementImpact::render($impact), 'dpe-fixture/direct requires dpe-fixture/mail'), 'Text must show the requester even without class references.');
    $relations = $wildcard->inspect('laravel/framework')['package']['outgoing_relations'];
    expect(in_array('replace', array_column(array_column($relations, 'evidence'), 'kind'), true), 'Framework replacements must be visible.');

    $manifest['require']['rcrowe/twigbridge'] = '^0.14';
    $lock['packages'][] = [
        'name' => 'rcrowe/twigbridge',
        'version' => 'v0.14.7',
        'autoload' => ['psr-4' => ['TwigBridge\\' => 'src/']],
    ];
    file_put_contents("$temp/composer.json", json_encode($manifest, JSON_THROW_ON_ERROR));
    file_put_contents("$temp/composer.lock", json_encode($lock, JSON_THROW_ON_ERROR));
    mkdir("$temp/resources/views/nested", 0700, true);
    file_put_contents("$temp/resources/views/nested/table.twig", '{{ rows }}');
    file_put_contents("$temp/resources/views/main.blade.php", 'Blade');
    symlink("$temp/resources/views/nested/table.twig", "$temp/resources/views/link.twig");
    expect(Inventory::read($temp)->impact('rcrowe/twigbridge')['impact']['template_review'] === null, 'Twig files need a provider reference before being associated with a package.');
    mkdir("$temp/bootstrap");
    file_put_contents("$temp/bootstrap/providers.php", '<?php return [\TwigBridge\ServiceProvider::class];');
    mkdir("$temp/routes");
    file_put_contents("$temp/bootstrap/app.php", <<<'CONFIG'
<?php

use Dpe\Fixture\Direct\Service as Guard;
use Dpe\Fixture\Wrapper\Service as Other;

$middleware->alias([
    'fixture.guard' => Guard::class, 'fixture.other' => Other::class,
    'duplicate' => Guard::class,
]);
$middleware->alias(['duplicate' => env('DYNAMIC_MIDDLEWARE')]);
$middleware->group('fixture.group', []);
$middleware->appendToGroup('fixture.group', [Guard::class, Other::class]);
$middleware->prependToGroup('fixture.group', Guard::class);
$middleware->group('changed', [Guard::class]);
$middleware->removeFromGroup('changed', Guard::class);
$middleware->group('outer', ['inner', env('GROUP_MEMBER'), 'unmapped']);
$middleware->group('inner', ['fixture.guard:write', 'duplicate', 'outer']);
CONFIG);
    file_put_contents("$temp/routes/web.php", <<<'ROUTES'
<?php

use Illuminate\Support\Facades\Route as Router;

Router::get('/fixture/one', fn () => ['ok' => true])->name('one')
    ->middleware(['fixture.guard:edit', 'fixture.other', 'duplicate', $dynamic]);
\Illuminate\Support\Facades\Route::post('/fixture/two', fn () => 2)->middleware('fixture.guard');
Router::get($uri, fn () => 3)->middleware('fixture.guard');
Router::get('/fixture/dynamic', fn () => 4)->middleware('fixture.' . 'guard');
Router::get('/fixture/removed', fn () => 4)->middleware('changed');
Router::get('/fixture/params', fn () => 4)->middleware('outer:write');
Router::group(['middleware' => ['fixture.group'], 'prefix' => 'outer'], function (): void {
    Router::get('first', fn () => 5);
    Router::group(['prefix' => 'inner'], static function (): void {
        Router::post('/second', fn () => 6);
        Router::get('/excluded', fn () => 7)->withoutMiddleware('fixture.group');
    });
});
Router::middleware('fixture.other')->middleware('outer')->prefix('fluent')->group(static function (): void {
    Router::get('nested', fn () => 8);
});
ROUTES);
    mkdir("$temp/app/Http");
    file_put_contents("$temp/app/Http/Kernel.php", <<<'PHP'
<?php
namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Dpe\Fixture\Direct\Service as Guard;
use Dpe\Fixture\Wrapper\Service as Other;

class Kernel extends HttpKernel
{
    protected $routeMiddleware = ['old-guard' => Guard::class, 'winner' => Other::class];
    protected $middlewareAliases = ['winner' => Guard::class];
    protected $middlewareGroups = ['legacy-group' => ['old-guard']];
    protected function skip($middlewareAliases = ['fake' => Guard::class]) {}
}
PHP);
    file_put_contents("$temp/routes/web.php", <<<'ROUTES'
Router::get('/legacy/group', fn () => 9)->middleware('legacy-group');
Router::get('/legacy/winner', fn () => 10)->middleware('winner');
Router::get('/legacy/fake', fn () => 11)->middleware('fake');
ROUTES . PHP_EOL, FILE_APPEND);
    mkdir("$temp/tests");
    file_put_contents("$temp/config/app.php", '<?php return ["alias" => \Dpe\Fixture\Direct\Service::class];');
    file_put_contents("$temp/tests/ImpactTest.php", <<<'PHP'
<?php
namespace Tests;

use App\Consumer as Subject;

class ImpactTest
{
    public function test_example(): void
    {
        $this->getJson('/fixture/one');
        $this->get('/fixture/two');
        $this->post('/fixture/' . 'two');
        $this->post('/fixture/two');
        $this->partialMock(Subject::class);
        config('app.debug');
        config('example.needed');
    }
}
PHP);
    file_put_contents("$temp/tests/UnrelatedTest.php", "<?php config('app.debug');");
    file_put_contents("$temp/tests/Broken.php", "<?php return [");
    $guard = Inventory::read($temp, true)->impact('dpe-fixture/direct');
    $targets = $guard['impact']['verification_targets'];
    expect(in_array('config/example.php', array_column($targets['configuration'], 'file'), true), 'Config references must be listed.');
    expect(array_column($targets['tests'], 'file') === ['tests/ImpactTest.php'], 'Broad app config and unrelated tests must not match.');
    expect(array_column($targets['tests'][0]['evidence'], 'kind') === ['application-class', 'route', 'route', 'config-key'], 'Route, app class, and config key need independent evidence.');
    expect(array_column($targets['tests'][0]['evidence'], 'value') === ['App\\Consumer', 'GET /fixture/one', 'POST /fixture/two', 'example.needed'], 'Only literal method-and-path matches and related keys are returned.');
    expect($targets['skipped_tests']->{'tests/Broken.php'} === 'parse-error' && !$targets['runtime_verified'], 'Unparsed test files and runtime uncertainty must be visible.');
    expect(str_contains(Dpe\DirectRequirementImpact::render($guard), 'Existing test candidates (1, not run)'), 'Tests are listed as candidates only.');
    $routes = $guard['impact']['middleware_routes'];
    expect(array_column($routes, 'path') === ['/fixture/one', '/fixture/two', '/outer/first', '/outer/inner/second', '/fluent/nested', '/legacy/group', '/legacy/winner'], 'Only literal and uniquely mapped middleware uses should join.');
    expect(array_column($routes, 'method') === ['GET', 'POST', 'GET', 'POST', 'GET', 'GET', 'GET'], 'Route method evidence must survive.');
    expect($routes[0]['line'] === 6 && $routes[0]['registration']['line'] === 7, 'Route and registration evidence must carry independent locations.');
    expect($routes[2]['via'] === 'middleware-group' && $routes[2]['alias'] === 'fixture.group', 'Grouped routes must report the matched group.');
    expect(array_column($routes[4]['middleware_chain'], 'name') === ['inner', 'fixture.guard:write'], 'A fluent route must preserve every group link and the alias parameters.');
    $diagnostics = array_column($guard['source_scan']['unresolved_middleware_groups'], 'reason');
    foreach (['cyclic-group', 'unresolved-alias', 'ambiguous-group', 'unresolved-name', 'dynamic-member'] as $reason) {
        expect(in_array($reason, $diagnostics, true), "Expected diagnostic: $reason.");
    }
    $wrapperRoutes = Inventory::read($temp, true)->inspect('dpe-fixture/wrapper')['package']['middleware_routes'];
    expect(!in_array('/fluent/nested', array_column($wrapperRoutes, 'path'), true), 'A later registrar middleware attribute replaces the earlier one.');
    expect($routes[5]['middleware_chain'][0]['file'] === 'app/Http/Kernel.php', 'Group links must cite the legacy Kernel.');
    expect($routes[6]['registration']['file'] === 'app/Http/Kernel.php', 'Modern alias property takes precedence in the Kernel.');
    expect(!in_array('/legacy/winner', array_column($wrapperRoutes, 'path'), true), 'Legacy alias shadowed by the newer property must not be reported.');
    expect(Inventory::read($temp)->inspect('dpe-fixture/direct')['package']['middleware_routes'] === [], 'Source scanning must remain opt-in for inspect.');
    expect(str_contains(Dpe\DirectRequirementImpact::render($guard), 'GET /fixture/one'), 'Impact text must show the route.');
    $twig = Inventory::read($temp)->impact('rcrowe/twigbridge');
    expect($twig['impact']['template_review']['paths'] === ['resources/views/nested/table.twig'], 'Only project Twig files should be candidates.');
    expect($twig['impact']['template_review']['provider_reference']['file'] === 'bootstrap/providers.php', 'Provider reference must be recorded as the anchor.');
    expect($twig['impact']['template_review']['runtime_usage'] === 'unknown', 'Template names must not be treated as observed rendering.');
    expect(str_contains(Dpe\DirectRequirementImpact::render($twig), 'Twig template candidates: 1'), 'Candidate count must appear in text.');
    foreach ($lock['packages'] as &$entry) {
        if ($entry['name'] === 'dpe-fixture/wrapper') {
            $entry['replace']['symfony/mailer'] = '^7.0';
        }
    }
    unset($entry);
    file_put_contents("$temp/composer.lock", json_encode($lock, JSON_THROW_ON_ERROR));
    file_put_contents("$temp/config/mail.php", '<?php return [];');
    file_put_contents("$temp/tests/MailSettingsTest.php", "<?php config('mail.mailers.smtp.require_tls');");
    $mail = Inventory::read($temp, true)->impact('dpe-fixture/wrapper')['impact']['verification_targets'];
    expect(in_array('laravel-mail-configuration', array_column($mail['configuration'], 'reason'), true), 'The Composer substitution should lead to Laravel mail configuration.');
    expect(in_array('tests/MailSettingsTest.php', array_column($mail['tests'], 'file'), true), 'Mail configuration tests should be candidates for a mailer replacement.');
    $beforeFixture = __DIR__ . '/../fixtures/laravel-mini';
    $afterManifest = json_decode(file_get_contents("$beforeFixture/composer.json"), true, 512, JSON_THROW_ON_ERROR);
    $afterLock = json_decode(file_get_contents("$beforeFixture/composer.lock"), true, 512, JSON_THROW_ON_ERROR);
    unset($afterManifest['require']['monolog/monolog']);
    foreach ($afterLock['packages'] as &$entry) {
        if ($entry['name'] === 'monolog/monolog') {
            $entry['source']['reference'] = 'fixture-changed-source';
        }
    }
    unset($entry);
    $afterLock['packages-dev'][] = ['name' => 'dpe-fixture/extra', 'version' => '1.0.0'];
    $afterLock['packages'] = array_values(array_filter($afterLock['packages'], fn (array $entry) => $entry['name'] !== 'symfony/yaml'));
    $after = "$temp/after";
    mkdir($after);
    file_put_contents("$after/composer.json", json_encode($afterManifest, JSON_THROW_ON_ERROR));
    file_put_contents("$after/composer.lock", json_encode($afterLock, JSON_THROW_ON_ERROR));
    $compared = $mini->impact('monolog/monolog', $after);
    $post = $compared['impact']['post_change'];
    expect($post['manifest_hash_status'] === ['before' => 'matches', 'after' => 'mismatch'], 'A changed manifest with a copied lock must be flagged.');
    expect(str_contains(Dpe\DirectRequirementImpact::render($compared), 'the after lock does not match its manifest'), 'Text must warn about a stale after lock.');
    expect($post['target']['after_requirement'] === null, 'After manifest must show the removed declaration.');
    expect($post['target']['after_lock']['version'] === $post['target']['before_lock']['version'], 'A remaining locked package must be visible.');
    expect(isset($post['changed']->{'monolog/monolog'}), 'A same-version change in a locked source reference must be recorded.');
    expect(isset($post['added']->{'dpe-fixture/extra'}, $post['removed']->{'symfony/yaml'}), 'Added and removed packages must be listed.');
    expect(str_contains(Dpe\DirectRequirementImpact::render($compared), 'Lock difference: 1 added, 1 removed, 1 changed'), 'Text must summarize the supplied lock diff.');
    unset($afterLock['content-hash']);
    file_put_contents("$after/composer.lock", json_encode($afterLock, JSON_THROW_ON_ERROR));
    expect($mini->impact('monolog/monolog', $after)['impact']['post_change']['manifest_hash_status']['after'] === 'unknown', 'Missing content hashes must not be treated as verified.');
    $afterManifest['name'] = 'dpe-fixture/other-project';
    file_put_contents("$after/composer.json", json_encode($afterManifest, JSON_THROW_ON_ERROR));
    try {
        $mini->impact('monolog/monolog', $after);
        throw new LogicException('A named unrelated project must be rejected.');
    } catch (RuntimeException $error) {
        expect(str_contains($error->getMessage(), 'different projects'), 'Manifest names must guard the comparison.');
    }
} finally {
    if (is_dir("$temp/after")) {
        unlink("$temp/after/composer.json");
        unlink("$temp/after/composer.lock");
        rmdir("$temp/after");
    }
    foreach (['config/app.php', 'config/mail.php', 'tests/Broken.php', 'tests/ImpactTest.php', 'tests/UnrelatedTest.php', 'tests/MailSettingsTest.php'] as $added) {
        if (is_file("$temp/$added")) {
            unlink("$temp/$added");
        }
    }
    if (is_dir("$temp/tests")) {
        rmdir("$temp/tests");
    }
    if (is_dir("$temp/resources/views")) {
        unlink("$temp/resources/views/link.twig");
        unlink("$temp/resources/views/main.blade.php");
        unlink("$temp/resources/views/nested/table.twig");
        rmdir("$temp/resources/views/nested");
        rmdir("$temp/resources/views");
        rmdir("$temp/resources");
    }
    if (is_dir("$temp/routes")) {
        unlink("$temp/routes/web.php");
        rmdir("$temp/routes");
    }
    if (is_dir("$temp/bootstrap")) {
        if (is_file("$temp/bootstrap/app.php")) {
            unlink("$temp/bootstrap/app.php");
        }
        unlink("$temp/bootstrap/providers.php");
        rmdir("$temp/bootstrap");
    }
    unlink("$temp/app/Unparseable.php");
    unlink("$temp/app/Consumer.php");
    if (is_dir("$temp/app/Http")) {
        unlink("$temp/app/Http/Kernel.php");
        rmdir("$temp/app/Http");
    }
    rmdir("$temp/app");
    if (is_file("$temp/config/logging.php")) {
        unlink("$temp/config/logging.php");
    }
    unlink("$temp/config/example.php");
    rmdir("$temp/config");
    unlink("$temp/composer.json");
    unlink("$temp/composer.lock");
    rmdir($temp);
}

echo "Inventory assertions passed.\n";
