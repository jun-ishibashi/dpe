<?php

declare(strict_types=1);

namespace Dpe;

use RuntimeException;
use stdClass;

final class LockComparison
{
    public static function compare(
        stdClass $manifest,
        stdClass $lock,
        stdClass $afterManifest,
        stdClass $afterLock,
        string $target,
    ): array {
        if (isset($manifest->name, $afterManifest->name) && $manifest->name !== $afterManifest->name) {
            throw new RuntimeException('The before and after manifests name different projects.');
        }

        $before = self::packages($lock);
        $after = self::packages($afterLock);
        $added = array_diff_key($after, $before);
        $removed = array_diff_key($before, $after);
        $changed = [];
        foreach (array_intersect_key($before, $after) as $name => $old) {
            if ($old !== $after[$name]) {
                $changed[$name] = ['before' => $old, 'after' => $after[$name]];
            }
        }
        return [
            'manifest_hash_status' => [
                'before' => self::manifestHashStatus($manifest, $lock),
                'after' => self::manifestHashStatus($afterManifest, $afterLock),
            ],
            'target' => [
                'before_requirement' => $manifest->require->{$target} ?? null,
                'after_requirement' => $afterManifest->require->{$target} ?? null,
                'before_lock' => $before[$target] ?? null,
                'after_lock' => $after[$target] ?? null,
            ],
            'added' => (object) $added,
            'removed' => (object) $removed,
            'changed' => (object) $changed,
            'runtime_verified' => false,
        ];
    }

    private static function manifestHashStatus(stdClass $manifest, stdClass $lock): string
    {
        $recorded = $lock->{'content-hash'} ?? null;
        if (!is_string($recorded) || !preg_match('/^[a-f0-9]{32}$/D', $recorded)) {
            return 'unknown';
        }

        // Follow the input conventions of Composer 2's Locker::getContentHash:
        // JSON objects are decoded as arrays and only dependency-relevant keys affect the hash.
        $manifestData = json_decode(json_encode($manifest, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $fields = array_intersect_key($manifestData, array_flip([
            'name', 'version', 'require', 'require-dev', 'conflict', 'replace', 'provide',
            'minimum-stability', 'prefer-stable', 'repositories', 'extra',
        ]));
        if (isset($manifestData['config']['platform'])) {
            $fields['config'] = ['platform' => $manifestData['config']['platform']];
        }
        ksort($fields, SORT_STRING);
        return hash('md5', json_encode($fields, JSON_THROW_ON_ERROR)) === $recorded ? 'matches' : 'mismatch';
    }

    private static function packages(stdClass $lock): array
    {
        $packages = [];
        foreach (['packages', 'packages-dev'] as $section) {
            if (!is_array($lock->{$section} ?? null)) {
                throw new RuntimeException("Expected an array at composer.lock#/$section.");
            }
            foreach ($lock->{$section} as $entry) {
                if (!$entry instanceof stdClass || !is_string($entry->name ?? null)
                    || !is_string($entry->version ?? null) || isset($packages[$entry->name])) {
                    throw new RuntimeException("Invalid or duplicate package at composer.lock#/$section.");
                }
                $packages[$entry->name] = [
                    'version' => $entry->version,
                    'scope' => $section === 'packages' ? 'production' : 'development',
                    'source_reference' => $entry->source->reference ?? null,
                    'dist_reference' => $entry->dist->reference ?? null,
                ];
            }
        }
        ksort($packages, SORT_STRING);
        return $packages;
    }

    public static function render(array $comparison): array
    {
        $target = $comparison['target'];
        $before = $target['before_lock']['version'] ?? 'absent';
        $after = $target['after_lock']['version'] ?? 'absent';
        $beforeRequirement = $target['before_requirement'] ?? 'absent';
        $afterRequirement = $target['after_requirement'] ?? 'absent';
        $lines = [
            'Supplied before/after Composer files',
            "  Direct production requirement: $beforeRequirement → $afterRequirement",
            "  Locked target version: $before → $after",
            '  Lock difference: ' . count((array) $comparison['added']) . ' added, '
                . count((array) $comparison['removed']) . ' removed, ' . count((array) $comparison['changed']) . ' changed',
        ];
        foreach ($comparison['manifest_hash_status'] as $snapshot => $status) {
            $label = ucfirst($snapshot);
            $lines[] = "  $label manifest/lock content hash: $status";
            if ($status === 'mismatch') {
                $lines[] = "  Warning: the $snapshot lock does not match its manifest. Verify it with Composer before using this as a resolved change.";
            } elseif ($status === 'unknown') {
                $lines[] = "  The $snapshot lock has no recognized Composer content hash.";
            }
        }
        foreach (['added', 'removed', 'changed'] as $kind) {
            foreach (array_slice((array) $comparison[$kind], 0, 4, true) as $name => $entry) {
                $detail = $kind === 'changed'
                    ? "{$entry['before']['version']} → {$entry['after']['version']}"
                    : $entry['version'];
                $lines[] = "    $kind: $name ($detail)";
            }
        }
        $lines[] = '  JSON includes all package changes and lock references. Runtime behavior was not checked.';
        return $lines;
    }
}
