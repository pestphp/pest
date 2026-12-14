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

    private const array TYPE_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY, T_CALLABLE, T_STATIC, '|', '?'];

    private const array INTERSECTION_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG];

    private const array TOKENS_BEFORE_A_DECLARED_TYPE = ['(', ',', ')', ']', T_STATIC, T_FINAL, T_ABSTRACT, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_PUBLIC_SET, T_PROTECTED_SET, T_PRIVATE_SET, T_READONLY, T_VAR];

    private const array TOKENS_AFTER_A_DECLARED_TYPE = [T_VARIABLE, T_ELLIPSIS, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG];

    private const array TOKENS_AFTER_A_RETURN_TYPE = ['{', ';', T_DOUBLE_ARROW];

    private const array TOKENS_BEFORE_A_PARAMETER_LIST = [T_FUNCTION, T_FN, T_USE];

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
        $first = self::typeStart($tokens, $index);
        $last = self::typeEnd($tokens, $index);

        $before = $tokens[$first - 1] ?? null;
        $after = $tokens[$last + 1] ?? null;

        if (! $before instanceof PhpToken || ! $after instanceof PhpToken) {
            return false;
        }

        return match (true) {
            $after->is(self::TOKENS_AFTER_A_DECLARED_TYPE) => $before->is(self::TOKENS_BEFORE_A_DECLARED_TYPE),
            $after->is(self::TOKENS_AFTER_A_RETURN_TYPE) => $before->text === ':' && self::closesParameterList($tokens, $first - 2),
            $before->is(T_CONST) => $index < $last,
            default => false,
        };
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function closesParameterList(array $tokens, int $closing): bool
    {
        if (($tokens[$closing] ?? null)?->text !== ')') {
            return false;
        }

        $cursor = $closing;
        $depth = 0;

        do {
            $depth += match ($tokens[$cursor]->text) {
                ')' => 1,
                '(' => -1,
                default => 0,
            };
            $cursor--;
        } while ($depth > 0 && isset($tokens[$cursor]));

        if (($tokens[$cursor] ?? null)?->is([...self::TOKENS_BEFORE_A_PARAMETER_LIST, '&']) !== true) {
            $cursor--;
        }

        if (($tokens[$cursor] ?? null)?->text === '&') {
            $cursor--;
        }

        return ($tokens[$cursor] ?? null)?->is(self::TOKENS_BEFORE_A_PARAMETER_LIST) === true;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function typeStart(array $tokens, int $index): int
    {
        $first = $index;

        while (isset($tokens[$first - 1])) {
            if ($tokens[$first - 1]->is(T_STATIC) && $tokens[$first]->text !== '|') {
                break;
            }

            if ($tokens[$first - 1]->is(self::TYPE_TOKENS)) {
                $first--;
            } elseif ($tokens[$first]->text === '|' && $tokens[$first - 1]->text === ')' && ($opening = self::groupOpening($tokens, $first - 1)) !== null) {
                $first = $opening;
            } else {
                break;
            }
        }

        return $first;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function typeEnd(array $tokens, int $index): int
    {
        $last = $index;

        while (isset($tokens[$last + 1])) {
            if ($tokens[$last + 1]->is(self::TYPE_TOKENS)) {
                $last++;
            } elseif ($tokens[$last]->text === '|' && $tokens[$last + 1]->text === '(' && ($closing = self::groupClosing($tokens, $last + 1)) !== null) {
                $last = $closing;
            } else {
                break;
            }
        }

        return $last;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function groupOpening(array $tokens, int $closing): ?int
    {
        for ($cursor = $closing - 1; isset($tokens[$cursor]); $cursor--) {
            if ($tokens[$cursor]->text === '(') {
                return $cursor;
            }

            if (! $tokens[$cursor]->is(self::INTERSECTION_TOKENS)) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function groupClosing(array $tokens, int $opening): ?int
    {
        for ($cursor = $opening + 1; isset($tokens[$cursor]); $cursor++) {
            if ($tokens[$cursor]->text === ')') {
                return $cursor;
            }

            if (! $tokens[$cursor]->is(self::INTERSECTION_TOKENS)) {
                return null;
            }
        }

        return null;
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

            for ($cursor = $index + 2; isset($tokens[$cursor]) && ! in_array($tokens[$cursor]->text, [';', '{'], true); $cursor++) {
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
