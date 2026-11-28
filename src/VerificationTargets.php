<?php

declare(strict_types=1);

namespace Dpe;

use CompileError;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class VerificationTargets
{
    public static function collect(string $directory, array $package, array $substitutions, array $rootAutoload): array
    {
        $config = [];
        $configKeys = [];
        $classes = [];
        foreach ($package['source_references'] as $reference) {
            $file = $reference['file'];
            $key = self::configKey($file);
            if (str_starts_with($file, 'config/') || str_starts_with($file, 'app/Config/')
                || in_array($file, ['bootstrap/app.php', 'bootstrap/providers.php'], true)) {
                $config[$file] ??= [
                    'file' => $file, 'line' => $reference['line'],
                    'reason' => 'package-reference', 'evidence' => $reference,
                ];
                // One alias in a broad configuration file does not implicate all of its keys.
                if ($key !== null && !in_array($key, ['app', 'services'], true)) {
                    $configKeys[$key] = $file;
                }
            } elseif (str_starts_with($file, 'app/')) {
                foreach (self::classesForFile($file, $rootAutoload) as $class) {
                    $classes[strtolower($class)] ??= $file;
                }
            }
        }
        foreach ($package['middleware_routes'] as $route) {
            $reference = $route['registration'];
            $config[$reference['file']] ??= [
                'file' => $reference['file'], 'line' => $reference['line'],
                'reason' => 'middleware-registration', 'evidence' => $reference,
            ];
        }

        $mailer = self::laravelMailerRequirement($package, $substitutions);
        if ($mailer !== null) {
            foreach (['config/mail.php', 'app/Config/mail.php'] as $file) {
                if (is_file("$directory/$file") && realpath("$directory/$file") === "$directory/$file") {
                    $config[$file] ??= [
                        'file' => $file, 'line' => null,
                        'reason' => 'laravel-mail-configuration', 'evidence' => $mailer,
                    ];
                    $configKeys['mail'] = $file;
                }
            }
        }

        $routes = [];
        foreach ($package['middleware_routes'] as $route) {
            $path = $route['path'];
            if (str_starts_with($path, '/') && !str_contains($path, '{')) {
                $routes[$route['method']][rtrim($path, '/') ?: '/'] = $route;
            }
        }
        [$tests, $skipped] = self::findTests($directory, $configKeys, $classes, $routes);
        ksort($config);
        return [
            'configuration' => array_values($config),
            'tests' => $tests,
            'skipped_tests' => (object) $skipped,
            'runtime_verified' => false,
        ];
    }

    private static function configKey(string $file): ?string
    {
        if (!preg_match('~^(?:config|app/Config)/([^/]+)\.php$~D', $file, $match)) {
            return null;
        }
        return $match[1];
    }

    private static function classesForFile(string $file, array $autoload): array
    {
        $classes = [];
        foreach ($autoload as $namespace => $paths) {
            foreach ((array) $paths as $path) {
                $prefix = trim($path, '/');
                $prefix = $prefix === '' ? '' : $prefix . '/';
                if (str_starts_with($prefix, './')) {
                    $prefix = substr($prefix, 2);
                }
                if (str_starts_with($file, $prefix)) {
                    $relative = substr($file, strlen($prefix), -4);
                    if (preg_match('~^[a-zA-Z_]\w*(?:/[a-zA-Z_]\w*)*$~D', $relative)) {
                        $classes[] = $namespace . str_replace('/', '\\', $relative);
                    }
                }
            }
        }
        return $classes;
    }

    private static function laravelMailerRequirement(array $package, array $substitutions): ?array
    {
        if ($package['name'] === 'symfony/mailer') {
            $substitutions[] = ['target' => 'symfony/mailer', 'consumers' => $package['incoming_relations']];
        }
        foreach ($substitutions as $substitution) {
            if ($substitution['target'] !== 'symfony/mailer') {
                continue;
            }
            foreach ($substitution['consumers'] as $consumer) {
                if ($consumer['from'] === 'laravel/framework' && $consumer['evidence']['kind'] === 'require') {
                    return $consumer['evidence'];
                }
            }
        }
        return null;
    }

    private static function findTests(string $directory, array $config, array $classes, array $routes): array
    {
        $folder = "$directory/tests";
        if (($config === [] && $classes === [] && $routes === []) || !is_dir($folder) || realpath($folder) !== $folder) {
            return [[], []];
        }

        $tests = [];
        $skipped = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($files as $item) {
            if ($item->isLink() || !$item->isFile() || $item->getExtension() !== 'php') {
                continue;
            }
            $file = substr($item->getPathname(), strlen($directory) + 1);
            $contents = @file_get_contents($item->getPathname());
            if ($contents === false) {
                $skipped[$file] = 'unreadable';
                continue;
            }
            try {
                $tokens = array_values(array_filter(PhpToken::tokenize($contents, TOKEN_PARSE), fn (PhpToken $token) => !$token->isIgnorable()));
            } catch (CompileError) {
                $skipped[$file] = 'parse-error';
                continue;
            }

            $matches = [];
            if ($classes !== []) {
                foreach (ClassReferences::classes($tokens, true) ?? [] as [$class, $line]) {
                    $source = $classes[strtolower($class)] ?? null;
                    if ($source !== null) {
                        $matches['application-class:' . $class] ??= self::match('application-class', $line, $class, $source);
                    }
                }
            }
            foreach ($tokens as $index => $token) {
                if (!$token->is(T_CONSTANT_ENCAPSED_STRING)) {
                    continue;
                }
                $value = ConfigClassValues::decode($token);
                if ($value === null) {
                    continue;
                }
                if (preg_match('/^([A-Za-z0-9_-]+)\.[A-Za-z0-9_.-]+$/D', $value, $key) && isset($config[$key[1]])) {
                    $matches['config-key:' . $value] ??= self::match('config-key', $token->line, $value, $config[$key[1]]);
                }
                $route = self::routeForTestLiteral($tokens, $index, $routes, $value);
                if ($route !== null) {
                    $label = "{$route['method']} {$route['path']}";
                    $matches['route:' . $label] ??= self::match('route', $token->line, $label, "{$route['file']}:{$route['route_line']}");
                }
            }
            if ($matches !== []) {
                $tests[$file] = ['file' => $file, 'evidence' => array_values($matches)];
            }
        }
        ksort($tests);
        usort($tests, fn (array $a, array $b) => self::testPriority($a) <=> self::testPriority($b));
        ksort($skipped);
        return [$tests, $skipped];
    }

    private static function testPriority(array $test): int
    {
        $priority = ['route' => 0, 'application-class' => 1, 'config-key' => 2];
        return min(array_map(fn (array $evidence) => $priority[$evidence['kind']], $test['evidence']));
    }

    public static function render(array $targets): array
    {
        $config = $targets['configuration'];
        $tests = $targets['tests'];
        $lines = ['Configuration to review (' . count($config) . ')'];
        foreach (array_slice($config, 0, 6) as $entry) {
            $location = $entry['file'] . ($entry['line'] === null ? '' : ':' . $entry['line']);
            $reason = match ($entry['reason']) {
                'package-reference' => 'references the package',
                'middleware-registration' => 'registers middleware used by a listed route',
                'laravel-mail-configuration' => 'Laravel uses Symfony Mailer',
            };
            $lines[] = "  $location — $reason";
        }
        $lines[] = 'Existing test candidates (' . count($tests) . ', not run)';
        foreach (array_slice($tests, 0, 6) as $test) {
            foreach (array_slice($test['evidence'], 0, 2) as $match) {
                $lines[] = "  {$test['file']}:{$match['line']} — {$match['value']} (from {$match['source']})";
            }
        }
        if ($tests === []) {
            $lines[] = '  No matching tests found in tests/ with the supported rules.';
        }
        if (count($config) > 6 || count($tests) > 6 || count((array) $targets['skipped_tests']) > 0
            || array_filter(array_slice($tests, 0, 6), fn (array $test) => count($test['evidence']) > 2)) {
            $lines[] = '  See --format=json for all candidates and skipped files.';
        }
        return $lines;
    }

    private static function routeForTestLiteral(array $tokens, int $index, array $routes, string $value): ?array
    {
        if ($routes === [] || !str_starts_with($value, '/') || ($tokens[$index - 4]->text ?? null) !== '$this'
            || !($tokens[$index - 3] ?? null)?->is(T_OBJECT_OPERATOR)
            || !($tokens[$index - 1] ?? null)?->is('(')
            || !($tokens[$index + 1] ?? null)?->is([',', ')'])) {
            return null;
        }
        $method = strtoupper($tokens[$index - 2]->text);
        if (str_ends_with($method, 'JSON')) {
            $method = substr($method, 0, -4);
        }
        return $routes[$method][rtrim($value, '/') ?: '/'] ?? null;
    }

    private static function match(string $kind, int $line, string $value, string $source): array
    {
        return ['kind' => $kind, 'line' => $line, 'value' => $value, 'source' => $source];
    }
}
