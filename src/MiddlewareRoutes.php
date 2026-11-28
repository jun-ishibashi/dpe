<?php

declare(strict_types=1);

namespace Dpe;

use PhpToken;

final class MiddlewareRoutes
{
    private const FACADE = 'Illuminate\\Support\\Facades\\Route';

    public static function registrations(array $tokens): array
    {
        $aliases = [];
        $groups = [];
        foreach ($tokens as $index => $token) {
            $method = strtolower($token->text);
            if (!in_array($method, ['alias', 'group', 'appendtogroup', 'prependtogroup', 'removefromgroup', 'replaceingroup'], true)
                || !($tokens[$index - 1] ?? null)?->is(T_OBJECT_OPERATOR)
                || !($tokens[$index - 2] ?? null)?->is(T_VARIABLE)
                || !($tokens[$index + 1] ?? null)?->is('(')) {
                continue;
            }
            [$arguments] = self::elements($tokens, $index + 1);
            if ($method === 'alias') {
                foreach (self::aliasEntries($tokens, self::arrayEntries($tokens, $arguments[0] ?? [])) as $alias => $indexes) {
                    $aliases[$alias] = array_merge($aliases[$alias] ?? [], $indexes);
                }
                continue;
            }

            $name = self::singleLiteral($tokens, $arguments[0] ?? []);
            if ($name === null || $name === '') {
                continue;
            }
            if (in_array($method, ['removefromgroup', 'replaceingroup'], true)) {
                $groups[$name][] = ['method' => 'unresolved', 'members' => [], 'line' => $token->line];
                continue;
            }
            $members = $arguments[1] ?? [];
            $entries = [];
            if ($members !== []) {
                if ($tokens[$members[0]]->is('[')) {
                    [$arrayEntries, $end] = self::elements($tokens, $members[0]);
                    $entries = $end === $members[1] ? $arrayEntries : [$members];
                } else {
                    $entries = [$members];
                }
            }
            $groups[$name][] = ['method' => $method, 'members' => self::groupMembers($tokens, $entries), 'line' => $token->line];
        }
        return [$aliases, $groups];
    }

    public static function kernelRegistrations(array $tokens): array
    {
        $frameworkKernel = 'Illuminate\Foundation\Http\Kernel';
        $baseNames = ['\\' . strtolower($frameworkKernel)];
        $open = null;
        foreach ($tokens as $index => $token) {
            if ($token->id === T_USE && strcasecmp(ltrim($tokens[$index + 1]->text ?? '', '\\'), $frameworkKernel) === 0) {
                $after = $tokens[$index + 2] ?? null;
                if ($after?->is(T_AS) && ($tokens[$index + 4] ?? null)?->is(';')) {
                    $baseNames[] = strtolower($tokens[$index + 3]->text);
                } elseif ($after?->is(';')) {
                    $baseNames[] = 'kernel';
                }
            }
            if ($token->id === T_CLASS && strcasecmp($tokens[$index + 1]->text ?? '', 'kernel') === 0
                && ($tokens[$index + 2] ?? null)?->is(T_EXTENDS)
                && in_array(strtolower($tokens[$index + 3]->text ?? ''), $baseNames, true)) {
                for ($open = $index + 4; isset($tokens[$open]) && !$tokens[$open]->is('{'); ++$open) {
                }
                break;
            }
        }

        $properties = [];
        $groups = [];
        if ($open === null) {
            return [[], []];
        }
        $depth = 0;
        for ($index = $open + 1; isset($tokens[$index]); ++$index) {
            $token = $tokens[$index];
            if ($token->is([ord('('), ord('['), ord('{'), T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;
            } elseif ($token->is([')', ']', '}'])) {
                if ($depth === 0) {
                    break;
                }
                --$depth;
            }
            if ($depth !== 0 || !$token->is(T_VARIABLE)
                || !in_array($token->text, ['$routeMiddleware', '$middlewareAliases', '$middlewareGroups'], true)
                || !($tokens[$index + 1] ?? null)?->is('=')
                || !($tokens[$index + 2] ?? null)?->is('[')) {
                continue;
            }
            [$entries] = self::elements($tokens, $index + 2);
            if ($token->text !== '$middlewareGroups') {
                $properties[$token->text] = self::aliasEntries($tokens, $entries);
                continue;
            }
            foreach ($entries as [$start, $end]) {
                $name = self::literal($tokens[$start]);
                if ($name === null || !($tokens[$start + 1] ?? null)?->is(T_DOUBLE_ARROW)) {
                    continue;
                }
                $members = self::arrayEntries($tokens, [$start + 2, $end]);
                $groups[$name][] = [
                    'method' => 'group',
                    'members' => self::groupMembers($tokens, $members),
                    'line' => $tokens[$start]->line,
                ];
            }
        }
        // Laravel merges these in this order, with middlewareAliases taking precedence.
        return [array_replace($properties['$routeMiddleware'] ?? [], $properties['$middlewareAliases'] ?? []), $groups];
    }

    private static function aliasEntries(array $tokens, array $entries): array
    {
        $aliases = [];
        foreach ($entries as [$start, $end]) {
            $alias = self::literal($tokens[$start]);
            if ($alias !== null && ($tokens[$start + 1] ?? null)?->is(T_DOUBLE_ARROW)) {
                $aliases[$alias][] = self::classLiteral($tokens, $start + 2, $end);
            }
        }
        return $aliases;
    }

    private static function groupMembers(array $tokens, array $entries): array
    {
        $members = [];
        foreach ($entries as $entry) {
            $members[] = [
                'class_index' => self::classLiteral($tokens, ...$entry),
                'name' => self::singleLiteral($tokens, $entry),
                'line' => $tokens[$entry[0]]->line,
            ];
        }
        return $members;
    }

    private static function classLiteral(array $tokens, int $start, int $end): ?int
    {
        return $end - $start === 3 && $tokens[$start]->is(TypeReferences::NAME_TOKENS)
            && $tokens[$start + 1]->is(T_DOUBLE_COLON) && strcasecmp($tokens[$start + 2]->text, 'class') === 0
            ? $start : null;
    }

    public static function uses(array $tokens, string $file): array
    {
        $facadeNames = ['\\' . strtolower(self::FACADE)];
        foreach ($tokens as $index => $token) {
            if ($token->id !== T_USE || strcasecmp(ltrim($tokens[$index + 1]->text ?? '', '\\'), self::FACADE) !== 0) {
                continue;
            }
            $afterImport = $tokens[$index + 2] ?? null;
            if ($afterImport?->is(';')) {
                $facadeNames[] = 'route';
            } elseif ($afterImport?->is(T_AS) && ($tokens[$index + 4] ?? null)?->is(';')) {
                $facadeNames[] = strtolower($tokens[$index + 3]->text);
            }
        }

        $groups = self::routeGroups($tokens, $facadeNames);
        $uses = [];
        foreach ($tokens as $index => $token) {
            $verb = strtolower($tokens[$index + 2]->text ?? '');
            if (!self::isFacadeCall($tokens, $index, $facadeNames)
                || !in_array($verb, ['get', 'post', 'put', 'patch', 'delete', 'options', 'any'], true)) {
                continue;
            }
            [$arguments, $next] = self::elements($tokens, $index + 3);
            $uri = self::singleLiteral($tokens, $arguments[0] ?? []);
            if ($uri === null) {
                continue;
            }
            $applied = [];
            $prefix = [];
            foreach ($groups as $group) {
                if ($index < $group['start'] || $index >= $group['end']) {
                    continue;
                }
                if ($group['prefix'] === null) {
                    continue 2;
                }
                $prefix[] = $group['prefix'];
                foreach ($group['middleware'] as $name => $line) {
                    $applied[$name] = $line;
                }
            }
            $excluded = false;
            while (($tokens[$next] ?? null)?->is(T_OBJECT_OPERATOR) && ($tokens[$next + 2] ?? null)?->is('(')) {
                [$parameters, $end] = self::elements($tokens, $next + 2);
                $method = strtolower($tokens[$next + 1]->text);
                if ($method === 'middleware') {
                    $applied = self::middlewareNames($tokens, $parameters[0] ?? []) + $applied;
                } elseif ($method === 'withoutmiddleware') {
                    $excluded = true;
                }
                $next = $end;
            }
            if ($excluded) {
                continue;
            }
            $path = $prefix === [] ? $uri : self::prefixedPath($prefix, $uri);
            foreach ($applied as $name => $line) {
                $uses[] = [
                    'alias' => explode(':', (string) $name, 2)[0],
                    'middleware' => (string) $name,
                    'method' => strtoupper($verb),
                    'path' => $path,
                    'file' => $file,
                    'line' => $line,
                    'route_line' => $token->line,
                ];
            }
        }
        return $uses;
    }

    private static function routeGroups(array $tokens, array $facadeNames): array
    {
        $groups = [];
        foreach ($tokens as $index => $token) {
            if (!self::isFacadeCall($tokens, $index, $facadeNames)) {
                continue;
            }
            $method = strtolower($tokens[$index + 2]->text);
            if (!in_array($method, ['group', 'middleware', 'prefix'], true)) {
                continue;
            }
            [$arguments, $next] = self::elements($tokens, $index + 3);
            $prefix = '';
            $middleware = [];
            if ($method === 'group') {
                $options = $arguments[0] ?? [];
                if ($options === [] || !$tokens[$options[0]]->is('[')) {
                    continue;
                }
                $callback = $arguments[1] ?? [];
                foreach (self::arrayEntries($tokens, $options) as [$key, $tail]) {
                    $option = self::literal($tokens[$key]);
                    if ($option === null || !($tokens[$key + 1] ?? null)?->is(T_DOUBLE_ARROW)) {
                        $prefix = null;
                        break;
                    }
                    if ($option === 'prefix') {
                        $prefix = self::singleLiteral($tokens, [$key + 2, $tail]);
                    } elseif ($option === 'middleware') {
                        $middleware = self::middlewareNames($tokens, [$key + 2, $tail]);
                    }
                }
            } else {
                $callback = [];
                // Consume static route registrar chains up to their group closure.
                while (true) {
                    if ($method === 'middleware') {
                        $middleware = self::middlewareNames($tokens, $arguments[0] ?? []);
                    } elseif ($method === 'prefix') {
                        $prefix = $prefix === null ? null : self::singleLiteral($tokens, $arguments[0] ?? []);
                    } elseif ($method === 'group') {
                        $callback = $arguments[0] ?? [];
                        break;
                    } elseif (!in_array($method, ['name', 'as', 'domain', 'namespace', 'where', 'scopebindings'], true)) {
                        $prefix = null;
                    }
                    if (!($tokens[$next] ?? null)?->is(T_OBJECT_OPERATOR) || !($tokens[$next + 2] ?? null)?->is('(')) {
                        break;
                    }
                    $method = strtolower($tokens[$next + 1]->text);
                    [$arguments, $next] = self::elements($tokens, $next + 2);
                }
            }
            if ($callback === []) {
                continue;
            }
            [$start, $end] = $callback;
            $function = $tokens[$start]->is(T_STATIC) ? $start + 1 : $start;
            if (($tokens[$function] ?? null)?->is(T_FUNCTION)) {
                $groups[] = compact('start', 'end', 'prefix', 'middleware');
            }
        }
        return $groups;
    }

    private static function isFacadeCall(array $tokens, int $index, array $facadeNames): bool
    {
        return in_array(strtolower($tokens[$index]->text), $facadeNames, true)
            && ($tokens[$index + 1] ?? null)?->is(T_DOUBLE_COLON)
            && ($tokens[$index + 3] ?? null)?->is('(');
    }

    private static function prefixedPath(array $prefix, string $uri): string
    {
        $parts = array_filter(array_map(fn (string $part) => trim($part, '/'), [...$prefix, $uri]), fn ($part) => $part !== '');
        return '/' . implode('/', $parts);
    }

    private static function middlewareNames(array $tokens, array $argument): array
    {
        if ($argument === []) {
            return [];
        }
        $entries = $tokens[$argument[0]]->is('[') ? self::arrayEntries($tokens, $argument) : [$argument];
        $names = [];
        foreach ($entries as $entry) {
            $literal = self::singleLiteral($tokens, $entry);
            if ($literal !== null && $literal !== '') {
                $names[$literal] = $tokens[$entry[0]]->line;
            }
        }
        return $names;
    }

    private static function arrayEntries(array $tokens, array $argument): array
    {
        if ($argument === [] || !$tokens[$argument[0]]->is('[')) {
            return [];
        }
        [$entries, $end] = self::elements($tokens, $argument[0]);
        return $end === $argument[1] ? $entries : [];
    }

    // Split a parsed argument or array list at its top-level commas.
    private static function elements(array $tokens, int $open): array
    {
        $depth = 0;
        $entries = [];
        $start = $open + 1;
        for ($index = $start; isset($tokens[$index]); ++$index) {
            $token = $tokens[$index];
            if ($token->is([ord('('), ord('['), ord('{'), T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;
            } elseif ($token->is([')', ']', '}'])) {
                if ($depth === 0) {
                    if ($start < $index) {
                        $entries[] = [$start, $index];
                    }
                    return [$entries, $index + 1];
                }
                --$depth;
            } elseif ($token->is(',') && $depth === 0) {
                $entries[] = [$start, $index];
                $start = $index + 1;
            }
        }
        return [[], count($tokens)];
    }

    private static function singleLiteral(array $tokens, array $entry): ?string
    {
        return $entry !== [] && $entry[1] - $entry[0] === 1 ? self::literal($tokens[$entry[0]]) : null;
    }

    private static function literal(PhpToken $token): ?string
    {
        return $token->is(T_CONSTANT_ENCAPSED_STRING) ? ConfigClassValues::decode($token) : null;
    }
}
