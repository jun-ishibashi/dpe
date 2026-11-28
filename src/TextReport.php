<?php

declare(strict_types=1);

namespace Dpe;

final class TextReport
{
    public static function render(array $report): string
    {
        $source = $report['source_scan'];
        $lines = [
            'Dependency Purpose Explorer ' . $report['analyzer_version'],
            'PHP files checked: ' . ($source['file_count'] - count((array) $source['skipped'])),
        ];
        if ($source['application_included']) {
            $lines[] = 'Application PHP files selected: ' . $source['application_file_count'];
        }
        foreach ($source['skipped'] as $file => $reason) {
            $lines[] = "  Skipped $file ($reason)";
        }

        if ($source['unresolved_config'] !== []) {
            $lines[] = 'Unresolved configuration values (no package attributed)';
            foreach ($source['unresolved_config'] as $entry) {
                $lines[] = "  {$entry['file']}:{$entry['line']} ({$entry['setting']})";
            }
        }

        if (isset($report['packages'])) {
            $lines[] = '';
            $lines[] = count($report['packages']) . ' packages';
            foreach ($report['packages'] as $package) {
                $references = count($package['source_references']);
                $lines[] = self::heading($package) . " | source references: $references";
            }
            $lines[] = '';
            $lines[] = 'Use inspect <package> --format=text to see the evidence.';
            return implode(PHP_EOL, $lines) . PHP_EOL;
        }

        $package = $report['package'];
        $lines[] = '';
        $lines[] = self::heading($package);
        $lines[] = 'Runtime usage: ' . $package['observed_usage'];
        $lines[] = 'Removal assessment: ' . $package['removal_assessment'];

        $lines[] = '';
        $lines[] = 'Why it is present';
        foreach ($package['root_requirements'] as $requirement) {
            $lines[] = '  Root requirement ' . $requirement['value'] . ' — ' . self::location($requirement);
        }
        $hasRequirement = $package['root_requirements'] !== [];
        foreach ($package['incoming_relations'] as $relation) {
            $evidence = $relation['evidence'];
            if ($evidence['kind'] === 'require') {
                $hasRequirement = true;
                $lines[] = "  Required by {$relation['from']} ({$evidence['value']}) — " . self::location($evidence);
            }
        }
        if (!$hasRequirement) {
            $lines[] = '  No direct or incoming requirement found in the scanned metadata.';
        }

        $lines[] = '';
        $lines[] = 'What the files show';
        $discovery = $package['laravel_discovery'];
        $lines[] = '  Laravel package discovery: ' . $discovery['state'];
        foreach ($discovery['evidence'] as $evidence) {
            $lines[] = '    ' . $evidence['kind'] . ' — ' . self::location($evidence);
        }
        foreach ($package['source_references'] as $reference) {
            $expression = match ($reference['expression']) {
                'config-class-string' => " ({$reference['setting']} class string)",
                'class-literal' => '',
                default => " ({$reference['expression']})",
            };
            $lines[] = '  ' . $reference['value'] . $expression . ' — ' . self::location($reference);
        }
        foreach ($package['declared_integration'] as $evidence) {
            $lines[] = '  ' . $evidence['kind'] . ' — ' . self::location($evidence);
        }
        array_push($lines, ...self::middlewareLines($package['middleware_routes']));
        return implode(PHP_EOL, $lines) . PHP_EOL;
    }

    public static function middlewareLines(array $routes): array
    {
        if ($routes === []) {
            return [];
        }

        $lines = ['', count($routes) . ' route middleware references'];
        foreach (array_slice($routes, 0, 6) as $route) {
            $registration = $route['registration'];
            $group = $route['via'] === 'middleware-group' ? ' [group]' : '';
            $lines[] = "  {$route['method']} {$route['path']} — {$route['alias']}$group ({$route['file']}:{$route['route_line']})";
            foreach ($route['middleware_chain'] ?? [] as $link) {
                $lines[] = "    {$link['group']} → {$link['name']} ({$link['file']}:{$link['line']})";
            }
            $lines[] = "    {$registration['value']} — {$registration['file']}:{$registration['line']}";
        }
        if (count($routes) > 6) {
            $lines[] = '  Full route list available with --format=json.';
        }
        return $lines;
    }

    private static function heading(array $package): string
    {
        $version = $package['locked_version'] ?? 'no locked version';
        return $package['name'] . ' ' . $version . ' [' . implode(', ', $package['declared_scope']) . ']';
    }

    private static function location(array $evidence): string
    {
        return $evidence['file'] . (isset($evidence['line']) ? ':' . $evidence['line'] : '#' . $evidence['pointer']);
    }
}
