<?php

declare(strict_types=1);

namespace Dpe;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class TwigTemplateReview
{
    public static function inspect(string $directory, array $package): ?array
    {
        if ($package['name'] !== 'rcrowe/twigbridge') {
            return null;
        }

        foreach ($package['source_references'] as $reference) {
            if (strcasecmp($reference['value'], 'TwigBridge\\ServiceProvider') === 0
                && $reference['expression'] === 'class-literal'
                && in_array($reference['file'], ['bootstrap/providers.php', 'config/app.php', 'app/Config/app.php'], true)) {
                $provider = $reference;
                break;
            }
        }
        if (!isset($provider)) {
            return null;
        }

        $paths = [];
        $folder = rtrim($directory, '/') . '/resources/views';
        if (is_dir($folder) && realpath($folder) === $folder) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($folder),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
            foreach ($iterator as $item) {
                if (!$item->isLink() && $item->isFile() && $item->getExtension() === 'twig') {
                    $paths[] = substr($item->getPathname(), strlen(rtrim($directory, '/')) + 1);
                }
            }
        }
        sort($paths, SORT_STRING);

        return [
            'kind' => 'twig-template-candidates',
            'provider_reference' => $provider,
            'search_root' => 'resources/views',
            'paths' => $paths,
            'runtime_usage' => 'unknown',
        ];
    }
}
