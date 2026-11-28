<?php

declare(strict_types=1);

namespace Dpe;

use SplQueue;

final class MiddlewareGroupResolver
{
    public static function resolve(array $groups, array $aliases): array
    {
        $resolved = [];
        $unresolved = [];
        foreach ($groups as $root => $definition) {
            $root = (string) $root;
            $resolved[$root] = [];
            $queue = new SplQueue();
            $queue->enqueue([$root, []]);
            $seen = [$root => true];

            while (!$queue->isEmpty()) {
                [$name, $chain] = $queue->dequeue();
                $definition = $groups[$name];
                if ($definition['ambiguous']) {
                    $unresolved[] = self::diagnostic($root, $name, $definition['file'], $definition['line'], 'ambiguous-group');
                    continue;
                }

                foreach ($definition['members'] as $member) {
                    if ($member['class_index'] !== null) {
                        if ($member['mapping'] !== null) {
                            $mapping = $member['mapping'];
                            $resolved[$root][$mapping['evidence']['value']] ??= $mapping + ['chain' => $chain];
                        }
                        continue;
                    }
                    $reference = $member['name'];
                    if ($reference === null || $reference === '') {
                        $unresolved[] = self::diagnostic($root, $name, $member['file'], $member['line'], 'dynamic-member');
                        continue;
                    }
                    $link = [
                        'group' => $name, 'name' => $reference,
                        'file' => $member['file'], 'line' => $member['line'],
                    ];
                    if (array_key_exists($reference, $groups)) {
                        $ancestorNames = [$root, ...array_column($chain, 'name')];
                        if (in_array($reference, $ancestorNames, true)) {
                            $unresolved[] = self::diagnostic($root, $name, $member['file'], $member['line'], 'cyclic-group', $reference);
                        } elseif (!isset($seen[$reference])) {
                            $seen[$reference] = true;
                            $queue->enqueue([$reference, [...$chain, $link]]);
                        }
                    } elseif (array_key_exists($aliasName = explode(':', $reference, 2)[0], $aliases)) {
                        $alias = $aliases[$aliasName];
                        if ($alias['unresolved']) {
                            $unresolved[] = self::diagnostic($root, $name, $member['file'], $member['line'], 'unresolved-alias', $reference);
                        } elseif ($alias['mapping'] !== null) {
                            $mapping = $alias['mapping'];
                            $resolved[$root][$mapping['evidence']['value']] ??= $mapping + ['chain' => [...$chain, $link]];
                        }
                    } else {
                        $unresolved[] = self::diagnostic($root, $name, $member['file'], $member['line'], 'unresolved-name', $reference);
                    }
                }
            }
        }
        return [$resolved, $unresolved];
    }

    private static function diagnostic(string $root, string $group, string $file, int $line, string $reason, ?string $name = null): array
    {
        return [
            'root_group' => $root,
            'group' => $group,
            'file' => $file,
            'line' => $line,
            'reason' => $reason,
            'name' => $name,
        ];
    }
}
