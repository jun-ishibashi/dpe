<?php

declare(strict_types=1);

namespace Dpe;

use RuntimeException;
use SplQueue;

final class DirectRequirementImpact
{
    public static function analyze(array $package, array $requirements, array $locked, array $incoming, ?array $templateReview): array
    {
        $name = $package['name'];
        if (!isset($requirements[$name]['direct-prod'])) {
            throw new RuntimeException("$name must be declared in composer.json require for this change.");
        }

        $path = self::remainingProductionPath($name, $requirements, $locked, $incoming);
        $substitutions = self::substitutionRequirements($package, $requirements, $locked, $incoming);
        $checks = [
            'Re-resolve the dependencies in a working copy and inspect the composer.lock diff.',
        ];
        if ($substitutions !== []) {
            $checks[] = 'Check which packages satisfy the listed replace/provide requirements after Composer re-resolves the lock.';
        }
        if ($package['source_references'] !== []) {
            $checks[] = 'Review the referenced code and settings before relying on an indirect dependency.';
            $checks[] = 'Run the app tests for the features shown by the references.';
        }

        if ($package['middleware_routes'] !== []) {
            $checks[] = 'Exercise the listed routes with the expected middleware behavior after making the change.';
        }
        if (!empty($templateReview['paths'])) {
            $checks[] = 'Identify which Twig views are rendered and test their replacement or continued rendering.';
        }

        return [
            'change' => 'drop-direct',
            'assessment' => 'review-needed',
            'declaration' => $requirements[$name]['direct-prod'],
            'remaining_locked_production_path' => $path,
            'substitution_requirements' => $substitutions,
            'source_references' => $package['source_references'],
            'template_review' => $templateReview,
            'middleware_routes' => $package['middleware_routes'],
            'runtime_usage' => $package['observed_usage'],
            'verification_steps' => $checks,
        ];
    }

    private static function substitutionRequirements(array $package, array $requirements, array $locked, array $incoming): array
    {
        $substitutions = [];
        foreach ($package['outgoing_relations'] as $relation) {
            if (!in_array($relation['evidence']['kind'], ['replace', 'provide'], true)) {
                continue;
            }
            $target = $relation['to'];
            $consumers = [];
            if (isset($requirements[$target]['direct-prod'])) {
                $consumers[] = [
                    'from' => null,
                    'evidence' => $requirements[$target]['direct-prod'],
                ];
            }
            foreach ($incoming[$target] ?? [] as $edge) {
                $consumer = $edge['from'];
                if ($edge['evidence']['kind'] === 'require' && $consumer !== $package['name']
                    && ($locked[$consumer]['lockScope'] ?? null) === 'production') {
                    $consumers[] = ['from' => $consumer, 'evidence' => $edge['evidence']];
                }
            }
            if ($consumers !== []) {
                $substitutions[] = ['target' => $target, 'declaration' => $relation['evidence'], 'consumers' => $consumers];
            }
        }
        return $substitutions;
    }

    private static function remainingProductionPath(string $target, array $requirements, array $locked, array $incoming): ?array
    {
        if (($locked[$target]['lockScope'] ?? null) !== 'production') {
            return null;
        }

        $queue = new SplQueue();
        $queue->enqueue($target);
        $parents = [$target => null];
        while (!$queue->isEmpty()) {
            $package = $queue->dequeue();
            if ($package !== $target && isset($requirements[$package]['direct-prod'])) {
                $root = $package;
                $edges = [];
                while ($package !== $target) {
                    $edge = $parents[$package];
                    $edges[] = $edge;
                    $package = $edge['to'];
                }
                return ['root_package' => $root, 'root_requirement' => $requirements[$root]['direct-prod'], 'edges' => $edges];
            }
            foreach ($incoming[$package] ?? [] as $edge) {
                $parent = $edge['from'];
                if ($edge['evidence']['kind'] !== 'require' || array_key_exists($parent, $parents)
                    || ($locked[$parent]['lockScope'] ?? null) !== 'production') {
                    continue;
                }
                $parents[$parent] = $edge;
                $queue->enqueue($parent);
            }
        }
        return null;
    }

    public static function render(array $result): string
    {
        $impact = $result['impact'];
        $name = $result['package']['name'];
        $version = $result['package']['locked_version'] ?? 'no locked version';
        $declaration = $impact['declaration'];
        $lines = [
            "DPE change report — $name ($version)",
            "Change: remove the direct production requirement at {$declaration['file']}#{$declaration['pointer']}",
            'Assessment: review-needed',
            '',
        ];

        if (isset($impact['post_change'])) {
            array_push($lines, ...LockComparison::render($impact['post_change']));
            $lines[] = '';
        }

        $path = $impact['remaining_locked_production_path'];
        if ($path === null) {
            $lines[] = 'No remaining exact-name production require path found in the scanned lock.';
        } else {
            $names = [$path['root_package'], ...array_column($path['edges'], 'to')];
            $lines[] = 'Package expected to remain with the current locked dependency chain:';
            $lines[] = '  Project → ' . implode(' → ', $names);
            $root = $path['root_requirement'];
            $lines[] = "  {$root['file']}#{$root['pointer']} ({$root['value']})";
            foreach ($path['edges'] as $edge) {
                $evidence = $edge['evidence'];
                $lines[] = "  {$evidence['file']}#{$evidence['pointer']} ({$evidence['value']})";
            }
        }
        $substitutions = $impact['substitution_requirements'];
        if ($substitutions !== []) {
            $lines[] = '';
            $lines[] = 'Composer replace/provide declarations to review:';
            foreach (array_slice($substitutions, 0, 5) as $substitution) {
                $declaration = $substitution['declaration'];
                $lines[] = "  {$name} {$declaration['kind']} {$substitution['target']} ({$declaration['value']})";
                $lines[] = "    {$declaration['file']}#{$declaration['pointer']}";
                foreach (array_slice($substitution['consumers'], 0, 3) as $consumer) {
                    $evidence = $consumer['evidence'];
                    $requester = $consumer['from'] ?? 'Project';
                    $lines[] = "    $requester requires {$substitution['target']} ({$evidence['value']}) — {$evidence['file']}#{$evidence['pointer']}";
                }
                if (count($substitution['consumers']) > 3) {
                    $lines[] = '    More consumers in --format=json.';
                }
            }
            if (count($substitutions) > 5) {
                $lines[] = '  More declarations in --format=json.';
            }
        }
        $references = $impact['source_references'];
        $lines[] = '';
        $locations = [];
        foreach ($references as $reference) {
            $location = "{$reference['file']}:{$reference['line']}";
            $locations[$location] ??= $reference;
        }
        // Show configuration alongside source uses in the short text report.
        usort($locations, fn (array $a, array $b) => strcmp($b['kind'], $a['kind']));
        $lines[] = count($references) . ' references across ' . count($locations) . ' source locations';
        foreach (array_slice($locations, 0, 6) as $reference) {
            $lines[] = "  {$reference['file']}:{$reference['line']} — {$reference['value']}";
        }
        if (count($references) > min(6, count($locations))) {
            $lines[] = '  Full list available with --format=json.';
        }

        $lines[] = '';
        $routes = TextReport::middlewareLines($impact['middleware_routes']);
        if ($routes !== []) {
            array_push($lines, ...$routes);
            $lines[] = '';
        }
        $templates = $impact['template_review'];
        if ($templates !== null) {
            $provider = $templates['provider_reference'];
            $lines[] = 'Twig template candidates: ' . count($templates['paths']);
            $lines[] = "  Provider reference: {$provider['file']}:{$provider['line']}";
            foreach (array_slice($templates['paths'], 0, 5) as $path) {
                $lines[] = "  $path";
            }
            if (count($templates['paths']) > 5) {
                $lines[] = '  Full template list available with --format=json.';
            }
            $lines[] = '';
        }
        array_push($lines, ...VerificationTargets::render($impact['verification_targets']));
        $lines[] = '';
        $unresolved = count($result['source_scan']['unresolved_config']);
        if ($unresolved > 0) {
            $lines[] = "$unresolved configuration values could not be attributed to a package. See --format=json for locations.";
        }
        $unresolvedGroups = count($result['source_scan']['unresolved_middleware_groups']);
        if ($unresolvedGroups > 0) {
            $lines[] = "$unresolvedGroups unresolved middleware group entries. See --format=json for locations.";
        }
        $lines[] = isset($impact['post_change'])
            ? 'Source and test candidates are from the before project. The runtime was not checked.'
            : 'Composer re-resolution and app runtime are unverified by this report.';
        $skipped = count((array) $result['source_scan']['skipped']);
        if ($skipped > 0) {
            $lines[] = "$skipped source files skipped. See --format=json for locations.";
        }
        foreach ($impact['verification_steps'] as $step) {
            $lines[] = "- $step";
        }
        return implode(PHP_EOL, $lines) . PHP_EOL;
    }
}
