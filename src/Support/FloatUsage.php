<?php

declare(strict_types=1);

namespace Pest\Support;

use Pest\Arch\Factories\ObjectDescriptionFactory;
use PhpToken;
use PHPUnit\Architecture\Elements\ObjectDescription;
use ReflectionClass;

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

    private const array NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    private const array CLASS_LIKE_KEYWORDS = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];

    private const array CLASS_MODIFIERS = [T_FINAL, T_ABSTRACT, T_READONLY];

    /**
     * @return list<int>
     */
    public static function linesOf(ObjectDescription $object): array
    {
        $contents = (string) file_get_contents($object->path);
        $tokens = self::tokens($contents);
        $uses = self::uses($tokens, $contents);
        $span = isset($object->reflectionClass) ? self::declarationSpan($tokens, $object->reflectionClass) : null;

        if ($span === null) {
            return array_values($uses);
        }

        [$start, $end] = $span;

        return array_values(array_filter($uses, fn (int $index): bool => $index >= $start && $index <= $end, ARRAY_FILTER_USE_KEY));
    }

    public static function firstLineOf(string $path): int
    {
        $object = ObjectDescriptionFactory::make($path);

        return ($object instanceof ObjectDescription ? self::linesOf($object) : self::lines($path))[0] ?? 0;
    }

    /**
     * @return list<int>
     */
    public static function lines(string $path): array
    {
        $contents = (string) file_get_contents($path);

        return array_values(self::uses(self::tokens($contents), $contents));
    }

    /**
     * @return list<PhpToken>
     */
    private static function tokens(string $contents): array
    {
        return array_values(array_filter(
            PhpToken::tokenize($contents),
            fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return array<int, int>
     */
    private static function uses(array $tokens, string $contents): array
    {
        $sourceLines = explode("\n", $contents);
        $namespace = '';
        $imports = [];
        $uses = [];

        foreach ($tokens as $index => $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespace = self::declaredNamespace($tokens, $index);
                $imports = [];
            }

            if ($token->is(T_USE)) {
                $imports = array_replace($imports, self::functionImports($tokens, $index));
            }

            if (self::usesFloat($tokens, $index, $imports, $namespace) && ! self::isSuppressed($sourceLines, $token->line)) {
                $uses[$index] = $token->line;
            }
        }

        return $uses;
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @param  ReflectionClass<object>  $class
     * @return array{int, int}|null
     */
    private static function declarationSpan(array $tokens, ReflectionClass $class): ?array
    {
        $line = $class->getStartLine();
        $namespace = '';

        foreach ($tokens as $index => $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespace = self::declaredNamespace($tokens, $index);
            }

            if ($line === false || $token->line < $line || ! $token->is(self::CLASS_LIKE_KEYWORDS)) {
                continue;
            }

            $declaredName = ltrim($namespace.'\\'.(($tokens[$index + 1] ?? null)->text ?? ''), '\\');

            if (strcasecmp($declaredName, $class->getName()) !== 0) {
                continue;
            }

            $end = self::closingBrace($tokens, $index);

            return $end === null ? null : [self::declarationStart($tokens, $index), $end];
        }

        return null;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function declarationStart(array $tokens, int $keyword): int
    {
        $first = $keyword;

        while (true) {
            $previous = $tokens[$first - 1] ?? null;

            if ($previous?->is(self::CLASS_MODIFIERS) === true) {
                $first--;
            } elseif ($previous?->text === ']' && ($opening = self::attributeOpening($tokens, $first - 1)) !== null) {
                $first = $opening;
            } else {
                return $first;
            }
        }
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function closingBrace(array $tokens, int $from): ?int
    {
        $depth = 0;

        for ($cursor = $from; isset($tokens[$cursor]); $cursor++) {
            if ($tokens[$cursor]->text === '{' || $tokens[$cursor]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($tokens[$cursor]->text === '}' && --$depth === 0) {
                return $cursor;
            }
        }

        return null;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function attributeOpening(array $tokens, int $closing): ?int
    {
        $depth = 0;

        for ($cursor = $closing; isset($tokens[$cursor]); $cursor--) {
            $depth += match (true) {
                $tokens[$cursor]->text === ']' => 1,
                $tokens[$cursor]->text === '[', $tokens[$cursor]->is(T_ATTRIBUTE) => -1,
                default => 0,
            };

            if ($depth === 0) {
                return $tokens[$cursor]->is(T_ATTRIBUTE) ? $cursor : null;
            }
        }

        return null;
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @param  array<string, string>  $imports
     */
    private static function usesFloat(array $tokens, int $index, array $imports, string $namespace): bool
    {
        $token = $tokens[$index];

        if ($token->is([T_DNUMBER, T_DOUBLE_CAST])) {
            return true;
        }

        if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
            return false;
        }

        if (self::namesConversionFunction($token, $imports, $namespace)) {
            return self::isFunctionCall($tokens, $index);
        }

        return strtolower(ltrim($token->text, '\\')) === 'float' && self::isTypePosition($tokens, $index);
    }

    /**
     * @param  array<string, string>  $imports
     */
    private static function namesConversionFunction(PhpToken $name, array $imports, string $namespace): bool
    {
        $text = strtolower(ltrim($name->text, '\\'));

        if ($name->is(T_NAME_FULLY_QUALIFIED)) {
            return in_array($text, self::CONVERSION_FUNCTIONS, true);
        }

        if (isset($imports[$text])) {
            return in_array($imports[$text], self::CONVERSION_FUNCTIONS, true);
        }

        return in_array($text, self::CONVERSION_FUNCTIONS, true)
            && ($namespace === '' || ! function_exists($namespace.'\\'.$text));
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private static function declaredNamespace(array $tokens, int $index): string
    {
        $name = $tokens[$index + 1] ?? null;

        return $name?->is([T_STRING, T_NAME_QUALIFIED]) === true ? $name->text : '';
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
     * @return array<string, string>
     */
    private static function functionImports(array $tokens, int $index): array
    {
        $imports = [];
        $statement = $tokens[$index + 1] ?? null;

        if (! $statement instanceof PhpToken || $statement->text === '(') {
            return [];
        }

        $statementKind = $statement->is([T_FUNCTION, T_CONST]) ? $statement->id : T_USE;
        $kind = $statementKind;
        $prefix = '';

        for ($cursor = $index + 1; isset($tokens[$cursor]) && $tokens[$cursor]->text !== ';'; $cursor++) {
            $name = $tokens[$cursor];

            if ($name->is([T_FUNCTION, T_CONST])) {
                $kind = $name->id;

                continue;
            }

            if ($name->text === ',') {
                $kind = $statementKind;

                continue;
            }

            if (! $name->is(self::NAME_TOKENS)) {
                continue;
            }

            if (($tokens[$cursor + 1] ?? null)?->is(T_NS_SEPARATOR) === true) {
                $prefix = $name->text.'\\';

                continue;
            }

            $imported = strtolower(ltrim($prefix.$name->text, '\\'));
            $alias = ($tokens[$cursor + 1] ?? null)?->is(T_AS) === true ? $tokens[$cursor + 2] ?? null : null;

            if ($alias instanceof PhpToken) {
                $cursor += 2;
            }

            if ($kind === T_FUNCTION) {
                $local = $alias instanceof PhpToken ? $alias->text : substr((string) strrchr('\\'.$imported, '\\'), 1);
                $imports[strtolower($local)] = $imported;
            }
        }

        return $imports;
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
