<?php

declare(strict_types=1);

namespace Dpe;

use CompileError;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use stdClass;

require_once __DIR__ . '/TypeReferences.php';
require_once __DIR__ . '/ConfigClassValues.php';
require_once __DIR__ . '/MiddlewareRoutes.php';
require_once __DIR__ . '/MiddlewareGroupResolver.php';

final class ClassReferences
{
    public static function scan(string $directory, stdClass $manifest, array $packages, bool $includeSource): array
    {
        $prefixes = [];
        $rootPrefixes = (array) ($manifest->autoload->{'psr-4'} ?? []);
        $rootPrefixes += (array) ($manifest->{'autoload-dev'}->{'psr-4'} ?? []);
        foreach ($rootPrefixes as $prefix => $paths) {
            // A root mapping can shadow a dependency's class.
            $prefixes[$prefix][''] = null;
        }
        foreach ($packages as $name => ['entry' => $entry, 'pointer' => $pointer]) {
            foreach ((array) ($entry->autoload->{'psr-4'} ?? []) as $prefix => $paths) {
                if ($prefix === '' || !str_ends_with($prefix, '\\') || $paths === []) {
                    continue;
                }
                $prefixes[$prefix][$name] = [
                    'file' => 'composer.lock',
                    'pointer' => "$pointer/autoload/psr-4/" . str_replace(['~', '/'], ['~0', '~1'], $prefix),
                    'value' => $prefix,
                ];
            }
        }

        $references = [];
        $skipped = [];
        $unresolved = [];
        $aliases = [];
        $groups = [];
        $routeUses = [];
        $files = self::files($directory, $includeSource);
        foreach ($files as $file => $scope) {
            $contents = @file_get_contents("$directory/$file");
            if ($contents === false) {
                $skipped[$file] = 'unreadable';
                continue;
            }
            try {
                $tokens = array_values(array_filter(
                    PhpToken::tokenize($contents, TOKEN_PARSE),
                    fn (PhpToken $token) => !$token->isIgnorable(),
                ));
                $classes = self::classes($tokens, $scope === 'application');
            } catch (CompileError) {
                $skipped[$file] = 'parse-error';
                continue;
            }
            if ($classes === null) {
                $skipped[$file] = 'unsupported-namespace';
                continue;
            }
            [$literalClasses, $fileUnresolved] = ConfigClassValues::scan($file, $tokens);
            array_push($unresolved, ...$fileUnresolved);
            [$registeredClasses, $registeredGroups] = !$includeSource ? [[], []] : match ($file) {
                'bootstrap/app.php' => MiddlewareRoutes::registrations($tokens),
                'app/Http/Kernel.php' => MiddlewareRoutes::kernelRegistrations($tokens),
                default => [[], []],
            };
            $classEvidence = [];
            foreach (array_merge($classes, $literalClasses) as $reference) {
                [$class, $line, $expression] = $reference;
                $owner = self::owner($class, $prefixes);
                if ($owner !== null) {
                    [$name, $mapping] = $owner;
                    $evidence = [
                        'kind' => $scope === 'config' ? 'config-class-reference' : 'application-class-reference',
                        'expression' => $expression,
                        'file' => $file,
                        'line' => $line,
                        'value' => $class,
                        'package_mapping' => $mapping,
                    ] + (isset($reference[3]) ? ['setting' => $reference[3]] : []);
                    $references[$name][] = $evidence;
                    if (($registeredClasses !== [] || $registeredGroups !== []) && isset($reference[4])) {
                        $classEvidence[$reference[4]] = ['package' => $name, 'evidence' => $evidence];
                    }
                }
            }
            foreach ($registeredClasses as $alias => $indexes) {
                $index = count($indexes) === 1 && !isset($aliases[$alias]) ? $indexes[0] : null;
                $aliases[$alias] = [
                    'mapping' => $index === null ? null : ($classEvidence[$index] ?? null),
                    'unresolved' => $index === null,
                ];
            }
            foreach ($registeredGroups as $name => $definitions) {
                $methods = array_column($definitions, 'method');
                $groups[$name] = [
                    'ambiguous' => isset($groups[$name]) || in_array('unresolved', $methods, true) || count(array_keys($methods, 'group', true)) > 1,
                    'file' => $file,
                    'line' => $definitions[0]['line'],
                    'members' => [],
                ];
                foreach ($definitions as $definition) {
                    foreach ($definition['members'] as $member) {
                        $index = $member['class_index'];
                        $member['mapping'] = $index === null ? null : ($classEvidence[$index] ?? null);
                        $member['file'] = $file;
                        $groups[$name]['members'][] = $member;
                    }
                }
            }
            if ($includeSource && str_starts_with($file, 'routes/')) {
                array_push($routeUses, ...MiddlewareRoutes::uses($tokens, $file));
            }
        }
        [$resolvedGroups, $unresolvedGroups] = MiddlewareGroupResolver::resolve($groups, $aliases);
        $middlewareRoutes = [];
        foreach ($routeUses as $route) {
            $name = $route['alias'];
            if (array_key_exists($route['middleware'], $resolvedGroups)) {
                foreach ($resolvedGroups[$route['middleware']] as $definition) {
                    $middlewareRoutes[$definition['package']][] = $route + [
                        'registration' => $definition['evidence'], 'via' => 'middleware-group', 'middleware_chain' => $definition['chain'],
                    ];
                }
            } elseif (isset($aliases[$name]['mapping'])) {
                $definition = $aliases[$name]['mapping'];
                $middlewareRoutes[$definition['package']][] = $route + [
                    'registration' => $definition['evidence'], 'via' => 'middleware-alias',
                ];
            }
        }
        return [$references, [
            'file_count' => count($files),
            'application_included' => $includeSource,
            'application_file_count' => count(array_keys($files, 'application', true)),
            'skipped' => (object) $skipped,
            'unresolved_config' => $unresolved,
            'unresolved_middleware_groups' => $unresolvedGroups,
        ], $middlewareRoutes];
    }

    private static function files(string $directory, bool $includeSource): array
    {
        $files = [];
        foreach (['bootstrap/app.php', 'bootstrap/providers.php'] as $file) {
            if (is_file("$directory/$file") && realpath("$directory/$file") === "$directory/$file") {
                $files[$file] = 'config';
            }
        }
        $folders = ['config' => 'config', 'app/Config' => 'config'];
        if ($includeSource) {
            $folders += ['app' => 'application', 'routes' => 'application'];
        }
        foreach ($folders as $path => $scope) {
            $folder = "$directory/$path";
            if (!is_dir($folder) || realpath($folder) !== $folder) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder));
            foreach ($iterator as $item) {
                if (!$item->isLink() && $item->isFile() && $item->getExtension() === 'php') {
                    $file = substr($item->getPathname(), strlen($directory) + 1);
                    $files[$file] ??= $scope;
                }
            }
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    public static function classes(array $tokens, bool $includeExpressions): ?array
    {
        $aliases = [];
        $firstComplexImport = count($tokens);
        $depth = 0;
        $namespace = null;
        foreach ($tokens as $index => $token) {
            if ($token->id === T_NAMESPACE) {
                $name = $tokens[$index + 1] ?? null;
                $end = $tokens[$index + 2] ?? null;
                if (!$includeExpressions || $namespace !== null || !$name?->is([T_STRING, T_NAME_QUALIFIED])
                    || !$end?->is(';')) {
                    return null;
                }
                $namespace = ['name' => $name->text, 'index' => $index];
            }
            if ($token->is([ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;
            } elseif ($token->id === ord('}')) {
                --$depth;
            }
            if ($depth !== 0 || $token->id !== T_USE) {
                continue;
            }
            $target = $tokens[$index + 1];
            if ($target->is(['(', T_FUNCTION, T_CONST])) {
                continue;
            }
            $parts = explode('\\', ltrim($target->text, '\\'));
            $alias = end($parts);
            $next = $tokens[$index + 2];
            if ($next->id === T_AS) {
                $alias = $tokens[$index + 3]->text;
                $next = $tokens[$index + 4];
            }
            if (!$next->is(';')) {
                $firstComplexImport = min($firstComplexImport, $index);
                continue;
            }
            $aliases[strtolower($alias)] = ['name' => implode('\\', $parts), 'index' => $index];
        }

        $classes = [];
        $types = $includeExpressions ? TypeReferences::collect($tokens) : [];
        foreach ($tokens as $index => $token) {
            $previous = $tokens[$index - 1] ?? null;
            if (!$token->is(TypeReferences::NAME_TOKENS)
                || $previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
                || in_array(strtolower($token->text), ['self', 'parent', 'static', 'int', 'float', 'bool', 'string', 'object', 'mixed', 'iterable', 'void', 'never', 'null', 'true', 'false'], true)) {
                continue;
            }
            $member = ($tokens[$index + 1] ?? null)?->is(T_DOUBLE_COLON) ? ($tokens[$index + 2] ?? null) : null;
            if ($member !== null && strcasecmp($member->text, 'class') === 0) {
                $expression = 'class-literal';
            } elseif ($includeExpressions && $member?->is([T_STRING, T_VARIABLE])) {
                $expression = 'static-access';
            } elseif ($includeExpressions && $member === null && $previous?->is(T_NEW)) {
                $expression = 'construction';
            } elseif (isset($types[$index])) {
                $expression = $types[$index];
            } else {
                continue;
            }
            if ($token->id === T_NAME_FULLY_QUALIFIED) {
                $classes[] = [ltrim($token->text, '\\'), $token->line, $expression, null, $index];
                continue;
            }

            $namespacePrefix = $namespace !== null && $namespace['index'] < $index ? $namespace['name'] . '\\' : '';
            if ($token->id === T_NAME_RELATIVE) {
                $classes[] = [$namespacePrefix . substr($token->text, strlen('namespace\\')), $token->line, $expression, null, $index];
                continue;
            }
            if ($index < $firstComplexImport) {
                $parts = explode('\\', $token->text);
                $import = $aliases[strtolower($parts[0])] ?? null;
                if ($import !== null && $import['index'] < $index) {
                    $parts[0] = $import['name'];
                    $name = implode('\\', $parts);
                } else {
                    $name = $namespacePrefix . $token->text;
                }
                $classes[] = [$name, $token->line, $expression, null, $index];
            }
        }
        return $classes;
    }

    private static function owner(string $class, array $prefixes): ?array
    {
        while (($offset = strrpos($class, '\\')) !== false) {
            $matches = $prefixes[substr($class, 0, $offset + 1)] ?? [];
            if ($matches !== []) {
                $package = array_key_first($matches);
                return count($matches) === 1 && $package !== '' ? [$package, $matches[$package]] : null;
            }
            $class = substr($class, 0, $offset);
        }
        return null;
    }
}
