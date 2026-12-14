<?php

declare(strict_types=1);

namespace Pest\Support;

use PhpToken;

/**
 * @internal
 */
final class FloatUsage
{
    private const array CONVERSION_FUNCTIONS = ['floatval', 'doubleval'];

    private const array TOKENS_BEFORE_A_MEMBER_NAME = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW];

    private const array TOKENS_BEFORE_A_TYPE = ['(', ',', '?', '|', T_PUBLIC, T_PROTECTED, T_PRIVATE, T_PUBLIC_SET, T_PROTECTED_SET, T_PRIVATE_SET, T_READONLY, T_STATIC, T_VAR, T_CONST];

    private const array TOKENS_AFTER_A_TYPE = [T_VARIABLE, T_ELLIPSIS, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, '|', '{', ';', T_DOUBLE_ARROW, T_STRING];

    /**
     * @return list<int>
     */
    public static function lines(string $path): array
    {
        $contents = (string) file_get_contents($path);
        $tokens = array_values(array_filter(
            PhpToken::tokenize($contents),
            fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));
        $conversionNames = [...self::CONVERSION_FUNCTIONS, ...self::conversionAliases($tokens)];
        $sourceLines = explode("\n", $contents);
        $lines = [];

        foreach ($tokens as $index => $token) {
            if (self::usesFloat($tokens, $index, $conversionNames) && ! self::isSuppressed($sourceLines, $token->line)) {
                $lines[] = $token->line;
            }
        }

        return $lines;
    }

    public static function firstLine(string $path): int
    {
        return self::lines($path)[0] ?? 0;
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @param  list<string>  $conversionNames
     */
    private static function usesFloat(array $tokens, int $index, array $conversionNames): bool
    {
        $token = $tokens[$index];

        if ($token->is([T_DNUMBER, T_DOUBLE_CAST])) {
            return true;
        }

        if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
            return false;
        }

        $name = strtolower(ltrim($token->text, '\\'));

        if (in_array($name, $conversionNames, true)) {
            return self::isFunctionCall($tokens, $index);
        }

        return $name === 'float' && self::isTypePosition($tokens, $index);
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function isFunctionCall(array $tokens, int $index): bool
    {
        $previous = $tokens[$index - 1] ?? null;
        $declaresReference = $previous?->text === '&' && ($tokens[$index - 2] ?? null)?->is(T_FUNCTION) === true;

        return ($tokens[$index + 1] ?? null)?->text === '('
            && $previous?->is(self::TOKENS_BEFORE_A_MEMBER_NAME) !== true
            && ! $declaresReference;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function isTypePosition(array $tokens, int $index): bool
    {
        $previous = $tokens[$index - 1] ?? null;
        $next = $tokens[$index + 1] ?? null;

        if ($previous === null || $next?->is(self::TOKENS_AFTER_A_TYPE) !== true) {
            return false;
        }

        if ($previous->text === ':') {
            return ($tokens[$index - 2] ?? null)?->text === ')';
        }

        return $previous->is(self::TOKENS_BEFORE_A_TYPE);
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return list<string>
     */
    private static function conversionAliases(array $tokens): array
    {
        $aliases = [];

        foreach ($tokens as $index => $token) {
            if (! $token->is(T_USE) || ($tokens[$index + 1] ?? null)?->is(T_FUNCTION) !== true) {
                continue;
            }

            for ($cursor = $index + 2; isset($tokens[$cursor]) && $tokens[$cursor]->text !== ';'; $cursor++) {
                $imported = strtolower(ltrim($tokens[$cursor]->text, '\\'));
                $alias = $tokens[$cursor + 2] ?? null;

                if (in_array($imported, self::CONVERSION_FUNCTIONS, true) && ($tokens[$cursor + 1] ?? null)?->is(T_AS) === true && $alias instanceof PhpToken) {
                    $aliases[] = strtolower($alias->text);
                }
            }
        }

        return $aliases;
    }

    /**
     * @param  list<string>  $sourceLines
     */
    private static function isSuppressed(array $sourceLines, int $line): bool
    {
        return str_contains($sourceLines[$line - 1] ?? '', '@pest-arch-ignore-line')
            || str_contains($sourceLines[$line - 2] ?? '', '@pest-arch-ignore-next-line');
    }
}
