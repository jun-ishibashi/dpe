<?php

declare(strict_types=1);

namespace Dpe;

use RuntimeException;
use stdClass;

require_once __DIR__ . '/ClassReferences.php';
require_once __DIR__ . '/DirectRequirementImpact.php';
require_once __DIR__ . '/TwigTemplateReview.php';
require_once __DIR__ . '/VerificationTargets.php';
require_once __DIR__ . '/LockComparison.php';

final class Inventory
{
    public const VERSION = '0.15.0-rc.2';

    private array $packages = [];
    private array $requirements = [];
    private array $incoming = [];
    private array $references;
    private array $sourceScan;
    private array $middlewareRoutes;

    private function __construct(
        private readonly stdClass $manifest,
        private readonly stdClass $lock,
        private readonly string $directory,
        bool $includeSource,
    ) {
        foreach (['packages', 'packages-dev'] as $section) {
            if (!is_array($lock->{$section} ?? null)) {
                throw new RuntimeException("Expected an array at composer.lock#/$section.");
            }
            foreach ($lock->{$section} as $index => $entry) {
                if (!($entry instanceof stdClass) || !is_string($entry->name ?? null)) {
                    throw new RuntimeException("Missing package name at composer.lock#/$section/$index.");
                }
                if (isset($this->packages[$entry->name])) {
                    throw new RuntimeException("Duplicate lock entry: {$entry->name}.");
                }
                $pointer = "/$section/$index";
                $relations = [];
                foreach (['require', 'replace', 'provide', 'conflict'] as $kind) {
                    foreach (self::map($entry->{$kind} ?? null) as $target => $constraint) {
                        if (!str_contains($target, '/')) {
                            continue;
                        }
                        $relation = [
                            'from' => $entry->name,
                            'to' => $target,
                            'evidence' => self::evidence(
                                $kind, 'composer.lock', "$pointer/$kind/" . self::pointer($target), $constraint
                            ),
                        ];
                        $relations[] = $relation;
                        $this->incoming[$target][] = $relation;
                    }
                }
                $lockScope = $section === 'packages-dev' ? 'development' : 'production';
                $this->packages[$entry->name] = compact('entry', 'pointer', 'relations', 'lockScope');
            }
        }

        foreach (['require' => 'direct-prod', 'require-dev' => 'direct-dev'] as $key => $scope) {
            foreach (self::map($manifest->{$key} ?? null) as $name => $constraint) {
                if (str_contains($name, '/')) {
                    $this->requirements[$name][$scope] = self::evidence(
                        'root-requirement', 'composer.json', "/$key/" . self::pointer($name), $constraint
                    );
                }
            }
        }
        [$this->references, $this->sourceScan, $this->middlewareRoutes] = ClassReferences::scan($directory, $manifest, $this->packages, $includeSource);
    }

    public static function read(string $directory, bool $includeSource = false): self
    {
        $directory = realpath($directory);
        if ($directory === false || !is_dir($directory)) {
            throw new RuntimeException('Project directory does not exist.');
        }
        return new self(
            self::readJson($directory, 'composer.json'),
            self::readJson($directory, 'composer.lock'),
            $directory,
            $includeSource,
        );
    }

    public function scan(): array
    {
        $names = array_keys($this->packages + $this->requirements);
        sort($names, SORT_STRING);
        return $this->metadata() + ['packages' => array_map($this->describe(...), $names)];
    }

    public function inspect(string $package): array
    {
        if (!isset($this->packages[$package]) && !isset($this->requirements[$package])) {
            throw new RuntimeException("Package not found in composer.json or composer.lock: $package");
        }
        return $this->metadata() + ['package' => $this->describe($package)];
    }

    public function impact(string $package, ?string $after = null): array
    {
        $report = $this->inspect($package);
        $report['impact'] = DirectRequirementImpact::analyze(
            $report['package'], $this->requirements, $this->packages, $this->incoming,
            TwigTemplateReview::inspect($this->directory, $report['package'])
        );
        $report['impact']['verification_targets'] = VerificationTargets::collect(
            $this->directory, $report['package'], $report['impact']['substitution_requirements'],
            (array) ($this->manifest->autoload->{'psr-4'} ?? []),
        );
        if ($after !== null) {
            $directory = realpath($after);
            if ($directory === false || !is_dir($directory)) {
                throw new RuntimeException('The --after project directory does not exist.');
            }
            $report['impact']['post_change'] = LockComparison::compare(
                $this->manifest, $this->lock, self::readJson($directory, 'composer.json'),
                self::readJson($directory, 'composer.lock'), $package,
            );
        }
        return $report;
    }

    private function metadata(): array
    {
        return [
            'schema_version' => 1,
            'analyzer_version' => self::VERSION,
            'coverage' => [
                'composer-manifest', 'composer-lock', 'laravel-discovery-metadata', 'laravel-config-class-references', 'laravel-config-class-strings',
                ...($this->sourceScan['application_included'] ? ['application-class-references', 'direct-route-middleware-aliases', 'route-middleware-groups', 'http-kernel-middleware'] : []),
            ],
            'source_scan' => $this->sourceScan,
        ];
    }

    private function describe(string $name): array
    {
        $locked = $this->packages[$name] ?? null;
        $requirements = $this->requirements[$name] ?? [];
        $integration = [];
        $discovery = ['state' => 'unknown', 'evidence' => []];
        if ($locked !== null) {
            $entry = $locked['entry'];
            $pointer = $locked['pointer'];
            $discovery = $this->discovery($name, $entry, $pointer);
            foreach (['autoload/files' => $entry->autoload->files ?? [], 'bin' => $entry->bin ?? []] as $key => $data) {
                if ($data !== []) {
                    $integration[] = self::evidence($key, 'composer.lock', "$pointer/$key", $data);
                }
            }
        }

        $references = $this->references[$name] ?? [];
        return [
            'name' => $name,
            'declared_scope' => array_keys($requirements) ?: ['transitive'],
            'locked_version' => $locked['entry']->version ?? null,
            'lock_scope' => $locked['lockScope'] ?? null,
            'root_requirements' => array_values($requirements),
            'incoming_relations' => $this->incoming[$name] ?? [],
            'outgoing_relations' => $locked['relations'] ?? [],
            'laravel_discovery' => $discovery,
            'declared_integration' => $integration,
            'source_references' => $references,
            'middleware_routes' => $this->middlewareRoutes[$name] ?? [],
            'observed_usage' => 'unknown',
            'purpose' => $this->purpose($discovery, $integration, $references),
            'removal_assessment' => 'review-needed',
        ];
    }

    private function purpose(array $discovery, array $integration, array $references): array
    {
        $explanations = [];
        foreach ($integration as $signal) {
            $description = $signal['kind'] === 'bin'
                ? 'Exposes a Composer binary.'
                : 'Declares files loaded by the Composer autoloader.';
            $explanations[] = ['description' => $description, 'evidence' => [$signal]];
        }
        if ($discovery['state'] === 'eligible') {
            $explanations[] = [
                'description' => 'Declares framework integration through Laravel package discovery.',
                'evidence' => $discovery['evidence'],
            ];
        }
        if ($references !== []) {
            $explanations[] = [
                'description' => 'Scanned PHP files reference classes associated with the package.',
                'evidence' => $references,
            ];
        }
        return [
            'status' => $references !== [] ? 'source-inference' : ($explanations === [] ? 'unknown' : 'metadata-inference'),
            'explanations' => $explanations,
        ];
    }

    private function discovery(string $name, stdClass $entry, string $pointer): array
    {
        $metadata = $entry->extra->laravel ?? null;
        $evidence = [];
        foreach (['providers', 'aliases'] as $key) {
            if (!empty($metadata->{$key})) {
                $evidence[] = self::evidence(
                    "discovery-$key", 'composer.lock', "$pointer/extra/laravel/$key", $metadata->{$key}
                );
            }
        }
        if ($evidence === []) {
            return ['state' => 'not-declared', 'evidence' => []];
        }

        $exclusions = self::exclusions($this->manifest->extra->laravel ?? null);
        foreach ($exclusions as $index => $excluded) {
            if ($excluded === $name || $excluded === '*') {
                $evidence[] = self::evidence(
                    'discovery-exclusion', 'composer.json', "/extra/laravel/dont-discover/$index", $excluded
                );
                return ['state' => 'excluded', 'evidence' => $evidence];
            }
        }

        foreach ($this->packages as ['entry' => $other, 'pointer' => $otherPointer]) {
            foreach (self::exclusions($other->extra->laravel ?? null) as $index => $excluded) {
                if ($excluded === $name) {
                    $evidence[] = self::evidence(
                        'discovery-exclusion', 'composer.lock',
                        "$otherPointer/extra/laravel/dont-discover/$index", $excluded
                    );
                    return ['state' => 'excluded-in-lock', 'evidence' => $evidence];
                }
            }
        }
        return ['state' => 'eligible', 'evidence' => $evidence];
    }

    private static function exclusions(mixed $metadata): array
    {
        $exclusions = $metadata->{'dont-discover'} ?? [];
        if (!is_array($exclusions) || array_filter($exclusions, fn ($name) => !is_string($name))) {
            throw new RuntimeException('Laravel dont-discover must be an array of package names.');
        }
        return $exclusions;
    }

    private static function evidence(string $kind, string $file, string $pointer, mixed $value): array
    {
        return ['kind' => $kind, 'file' => $file, 'pointer' => $pointer, 'value' => $value];
    }

    private static function pointer(string $key): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $key);
    }

    private static function map(mixed $value): array
    {
        return $value instanceof stdClass ? get_object_vars($value) : [];
    }

    private static function readJson(string $directory, string $file): stdClass
    {
        $contents = @file_get_contents("$directory/$file");
        if ($contents === false) {
            throw new RuntimeException("Could not read $file. Set --project to a folder with composer.json and composer.lock.");
        }
        $data = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        if (!$data instanceof stdClass) {
            throw new RuntimeException("Expected a JSON object in $file.");
        }
        return $data;
    }
}
