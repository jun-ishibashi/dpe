<?php

declare(strict_types=1);

namespace Dpe;

use PhpToken;

final class TypeReferences
{
    public const NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];

    public static function collect(array $tokens): array
    {
        $references = [];
        foreach ($tokens as $index => $token) {
            if ($token->is([T_EXTENDS, T_IMPLEMENTS])) {
                $referenceKind = $token->id === T_EXTENDS ? 'extends' : 'implements';
                for ($name = $index + 1; ($tokens[$name] ?? null)?->is(self::NAME_TOKENS); $name += 2) {
                    $references[$name] = $referenceKind;
                    if (!($tokens[$name + 1] ?? null)?->is(',')) {
                        break;
                    }
                }
            }
            if ($token->is([T_FUNCTION, T_FN])) {
                self::signature($tokens, $index + 1, $references);
            } elseif ($token->id === T_VARIABLE) {
                self::property($tokens, $index - 1, $references);
            } elseif ($token->id === T_CATCH) {
                for ($type = $index + 2; ($tokens[$type] ?? null)?->is(self::NAME_TOKENS); $type += 2) {
                    $references[$type] = 'catch-type';
                    if (!($tokens[$type + 1] ?? null)?->is('|')) {
                        break;
                    }
                }
            } elseif ($token->id === T_INSTANCEOF && ($tokens[$index + 1] ?? null)?->is(self::NAME_TOKENS)
                && !($tokens[$index + 2] ?? null)?->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                $references[$index + 1] = 'instanceof';
            }
        }
        return $references;
    }

    private static function property(array $tokens, int $index, array &$references): void
    {
        $names = [];
        while ($index >= 0 && self::isTypePart($tokens[$index])) {
            if ($tokens[$index]->is(self::NAME_TOKENS)) {
                $names[] = $index;
            }
            --$index;
        }
        $modifier = $tokens[$index] ?? null;
        if (!$modifier?->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_READONLY, T_VAR])
            && !in_array($modifier?->getTokenName(), ['T_PUBLIC_SET', 'T_PROTECTED_SET', 'T_PRIVATE_SET'], true)) {
            return;
        }
        foreach ($names as $name) {
            // Promoted properties already have evidence from the constructor signature.
            $references[$name] ??= 'property-type';
        }
    }

    private static function isTypePart(PhpToken $token): bool
    {
        return $token->is(self::NAME_TOKENS) || $token->is([T_ARRAY, T_CALLABLE])
            || in_array($token->text, ['?', '|', '&', '(', ')'], true);
    }

    private static function signature(array $tokens, int $index, array &$references): void
    {
        if (($tokens[$index]->text ?? null) === '&') {
            ++$index;
        }
        if (($tokens[$index] ?? null)?->is(T_STRING)) {
            ++$index;
        }
        if (!($tokens[$index] ?? null)?->is('(')) {
            return;
        }

        $nested = 0;
        $beforeVariable = true;
        $parameterTypes = [];
        for (++$index; isset($tokens[$index]); ++$index) {
            $token = $tokens[$index];
            if ($token->is(')') && $nested === 0) {
                break;
            }
            if ($token->is(',') && $nested === 0) {
                $beforeVariable = true;
                $parameterTypes = [];
            } elseif ($token->is(T_VARIABLE) && $nested === 0 && $beforeVariable) {
                foreach ($parameterTypes as $type) {
                    $references[$type] = 'parameter-type';
                }
                $beforeVariable = false;
            } elseif ($beforeVariable && $nested === 0 && $token->is(self::NAME_TOKENS)) {
                $parameterTypes[] = $index;
            }
            if ($beforeVariable && $token->is('(') && $nested === 0) {
                // Parenthesized intersections in DNF types appear before the variable.
                while (isset($tokens[++$index]) && !$tokens[$index]->is(')')) {
                    if ($tokens[$index]->is(self::NAME_TOKENS)) {
                        $parameterTypes[] = $index;
                    }
                }
                continue;
            }
            if ($token->is([ord('('), ord('['), ord('{'), T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$nested;
            } elseif ($token->is([')', ']', '}'])) {
                --$nested;
            }
        }

        ++$index;
        if (($tokens[$index] ?? null)?->is(T_USE) && ($tokens[$index + 1] ?? null)?->is('(')) {
            do {
                ++$index;
            } while (isset($tokens[$index]) && !$tokens[$index]->is(')'));
            ++$index;
        }
        if (!($tokens[$index] ?? null)?->is(':')) {
            return;
        }
        for (++$index; isset($tokens[$index]); ++$index) {
            $type = $tokens[$index];
            if ($type->is(self::NAME_TOKENS)) {
                $references[$index] = 'return-type';
            } elseif (!self::isTypePart($type) && $type->id !== T_STATIC) {
                break;
            }
        }
    }
}
