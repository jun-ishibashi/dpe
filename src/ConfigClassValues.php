<?php

declare(strict_types=1);

namespace Dpe;

use PhpToken;

final class ConfigClassValues
{
    private const SETTINGS = [
        'config/logging.php' => ['handler', 'via', 'processor'],
        'app/Config/logging.php' => ['handler', 'via', 'processor'],
        'config/auth.php' => ['model'],
        'app/Config/auth.php' => ['model'],
    ];

    public static function scan(string $file, array $tokens): array
    {
        $classes = [];
        $unresolved = [];
        $settings = self::SETTINGS[$file] ?? [];
        if ($settings === []) {
            return [$classes, $unresolved];
        }

        foreach ($tokens as $index => $key) {
            if (!$key->is(T_CONSTANT_ENCAPSED_STRING) || !($tokens[$index + 1] ?? null)?->is(T_DOUBLE_ARROW)) {
                continue;
            }
            $setting = self::decode($key);
            if (!in_array($setting, $settings, true)) {
                continue;
            }

            $start = $tokens[$index + 2];
            $tail = $tokens[$index + 3] ?? null;
            if ($start->is(T_CONSTANT_ENCAPSED_STRING) && self::endsValue($tail)) {
                $class = self::decode($start);
                if ($class !== null && self::isQualifiedClass($class)) {
                    $classes[] = [ltrim($class, '\\'), $start->line, 'config-class-string', $setting];
                    continue;
                }
            }
            if ($start->is(TypeReferences::NAME_TOKENS) && $tail?->is(T_DOUBLE_COLON)
                && strcasecmp($tokens[$index + 4]->text ?? '', 'class') === 0
                && self::endsValue($tokens[$index + 5] ?? null)) {
                // The existing class-name resolver handles this expression.
                continue;
            }
            $unresolved[] = ['file' => $file, 'line' => $start->line, 'setting' => $setting];
        }
        return [$classes, $unresolved];
    }

    private static function endsValue(?PhpToken $token): bool
    {
        return $token?->is([',', ']', ')']) ?? false;
    }

    public static function decode(PhpToken $token): ?string
    {
        $body = substr($token->text, 1, -1);
        if (str_starts_with($token->text, "'")) {
            return strtr($body, ["\\\\" => "\\", "\\'" => "'"]);
        }
        // Limit double-quoted strings to simple namespace separators without other escapes.
        return str_contains(str_replace("\\\\", '', $body), "\\") ? null : str_replace("\\\\", "\\", $body);
    }

    private static function isQualifiedClass(string $class): bool
    {
        $segments = explode('\\', str_starts_with($class, '\\') ? substr($class, 1) : $class);
        return count($segments) > 1
            && !array_filter($segments, fn (string $segment) => !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segment));
    }
}
