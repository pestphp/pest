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

    private const array TOKENS_BEFORE_A_MEMBER_NAME = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CASE];

    private const array TEXTS_AFTER_A_NAME_THAT_IS_NOT_A_TYPE = ['=', '(', ':'];

    /**
     * @return list<int>
     */
    public static function lines(string $path): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize((string) file_get_contents($path)),
            fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));

        $lines = [];

        foreach ($tokens as $index => $token) {
            if (self::usesFloat($token, $tokens[$index - 1] ?? null, $tokens[$index + 1] ?? null)) {
                $lines[] = $token->line;
            }
        }

        return $lines;
    }

    public static function firstLine(string $path): int
    {
        return self::lines($path)[0] ?? 0;
    }

    private static function usesFloat(PhpToken $token, ?PhpToken $previous, ?PhpToken $next): bool
    {
        if ($token->is([T_DNUMBER, T_DOUBLE_CAST])) {
            return true;
        }

        if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || $previous?->is(self::TOKENS_BEFORE_A_MEMBER_NAME) === true) {
            return false;
        }

        $name = strtolower(ltrim($token->text, '\\'));

        if (in_array($name, self::CONVERSION_FUNCTIONS, true)) {
            return $next?->text === '(';
        }

        return $name === 'float' && ! in_array($next?->text, self::TEXTS_AFTER_A_NAME_THAT_IS_NOT_A_TYPE, true);
    }
}
