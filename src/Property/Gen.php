<?php

declare(strict_types=1);

namespace Pest\Property;

use DeepCopy\DeepCopy;
use Pest\Exceptions\InvalidArgumentException;
use Pest\Exceptions\ShouldNotHappen;

final class Gen
{
    private const float LIST_CONTINUATION_PROBABILITY = 0.875;

    private const int DIGITS_OF_THE_LARGEST_INTEGER = 19;

    private const string PRINTABLE_ASCII = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 !"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    /**
     * @return Arbitrary<int>
     */
    public static function integers(int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): Arbitrary
    {
        self::ensureOrdered($min, $max);

        return new Arbitrary(match (true) {
            $min >= 0 => fn (Choices $choices): int => $min + $choices->draw($max - $min),
            $max < 0 => fn (Choices $choices): int => $max - $choices->draw($max - $min),
            default => fn (Choices $choices): int => $choices->draw(1) === 0
                ? $choices->draw($max)
                : -1 - $choices->draw(-($min + 1)),
        });
    }

    /**
     * @return Arbitrary<bool>
     */
    public static function booleans(): Arbitrary
    {
        return new Arbitrary(fn (Choices $choices): bool => $choices->draw(1) === 1);
    }

    /**
     * @template TValue
     *
     * @param  TValue  $value
     * @return Arbitrary<TValue>
     */
    public static function constant(mixed $value): Arbitrary
    {
        return new Arbitrary(fn (Choices $choices): mixed => self::copy($value));
    }

    /**
     * @template TValue
     *
     * @param  TValue  ...$values
     * @return Arbitrary<TValue>
     */
    public static function elements(mixed ...$values): Arbitrary
    {
        $values = array_values($values);

        if ($values === []) {
            throw new InvalidArgumentException('Gen::elements() needs one value or more.');
        }

        return new Arbitrary(fn (Choices $choices): mixed => self::copy($values[$choices->draw(count($values) - 1)]));
    }

    /**
     * @template TValue
     *
     * @param  Arbitrary<TValue>  ...$arbitraries
     * @return Arbitrary<TValue>
     */
    public static function oneOf(Arbitrary ...$arbitraries): Arbitrary
    {
        $arbitraries = array_values($arbitraries);

        if ($arbitraries === []) {
            throw new InvalidArgumentException('Gen::oneOf() needs one generator or more.');
        }

        return new Arbitrary(fn (Choices $choices): mixed => $arbitraries[$choices->draw(count($arbitraries) - 1)]->generate($choices));
    }

    /**
     * @template TValue
     *
     * @param  Arbitrary<TValue>  $element
     * @return Arbitrary<list<TValue>>
     */
    public static function lists(Arbitrary $element, int $minSize = 0, int $maxSize = 100): Arbitrary
    {
        self::ensureSizes($minSize, $maxSize);

        return new Arbitrary(function (Choices $choices) use ($element, $minSize, $maxSize): array {
            $items = [];

            while (self::continuesList($choices, count($items), $minSize, $maxSize)) {
                $items[] = $element->generate($choices);
            }

            return $items;
        });
    }

    /**
     * @return Arbitrary<string>
     */
    public static function strings(int $minLength = 0, int $maxLength = 100, string $alphabet = self::PRINTABLE_ASCII): Arbitrary
    {
        $characters = preg_split('//u', $alphabet, -1, PREG_SPLIT_NO_EMPTY);

        if ($characters === false || $characters === []) {
            throw new InvalidArgumentException('Gen::strings() needs an alphabet of valid UTF-8 with one character or more.');
        }

        return self::lists(self::elements(...$characters), $minLength, $maxLength)
            ->map(fn (array $characters): string => implode('', $characters));
    }

    /**
     * @return Arbitrary<numeric-string>
     */
    public static function decimals(string $min, string $max, int $scale = 2): Arbitrary
    {
        if ($scale < 0 || $scale > self::DIGITS_OF_THE_LARGEST_INTEGER) {
            throw new InvalidArgumentException(sprintf('Gen::decimals() needs a scale from 0 to %d, and the scale is [%d].', self::DIGITS_OF_THE_LARGEST_INTEGER, $scale));
        }

        return self::integers(self::toMinorUnits($min, $scale), self::toMinorUnits($max, $scale))
            ->map(fn (int $minorUnits): string => self::fromMinorUnits($minorUnits, $scale));
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, Arbitrary<mixed>>  $arbitraries
     * @return Arbitrary<array<TKey, mixed>>
     */
    public static function shape(array $arbitraries): Arbitrary
    {
        return new Arbitrary(fn (Choices $choices): array => array_map(
            fn (Arbitrary $arbitrary): mixed => $arbitrary->generate($choices),
            $arbitraries,
        ));
    }

    /**
     * @template TValue
     *
     * @param  TValue  $value
     * @return TValue
     */
    private static function copy(mixed $value): mixed
    {
        return is_object($value) || is_array($value) ? new DeepCopy()->skipUncloneable()->copy($value) : $value;
    }

    private static function continuesList(Choices $choices, int $size, int $minSize, int $maxSize): bool
    {
        return match (true) {
            $size < $minSize => true,
            $size >= $maxSize => false,
            default => $choices->flip(self::LIST_CONTINUATION_PROBABILITY),
        };
    }

    private static function ensureOrdered(int $min, int $max): void
    {
        if ($min > $max) {
            throw new InvalidArgumentException(sprintf('The minimum [%d] is greater than the maximum [%d].', $min, $max));
        }
    }

    private static function ensureSizes(int $minSize, int $maxSize): void
    {
        if ($minSize < 0) {
            throw new InvalidArgumentException(sprintf('The minimum size [%d] is less than 0.', $minSize));
        }

        self::ensureOrdered($minSize, $maxSize);
    }

    private static function toMinorUnits(string $decimal, int $scale): int
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $decimal, $parts) !== 1) {
            throw new InvalidArgumentException(sprintf('The bound [%s] is not a decimal number, such as "-12.50".', $decimal));
        }

        $fraction = $parts[3] ?? '';

        if (strlen($fraction) > $scale) {
            throw new InvalidArgumentException(sprintf('The bound [%s] has more than %d decimal places.', $decimal, $scale));
        }

        if (ltrim($parts[2].$fraction, '0') === '') {
            return 0;
        }

        if (strlen(ltrim($parts[2].$fraction, '0')) + $scale - strlen($fraction) > self::DIGITS_OF_THE_LARGEST_INTEGER) {
            throw self::outOfRange($decimal, $scale);
        }

        $digits = ltrim($parts[2].str_pad($fraction, $scale, '0'), '0');
        $minorUnits = filter_var($parts[1].($digits === '' ? '0' : $digits), FILTER_VALIDATE_INT);

        if ($minorUnits === false) {
            throw self::outOfRange($decimal, $scale);
        }

        return $minorUnits;
    }

    private static function outOfRange(string $decimal, int $scale): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('The bound [%s] is outside the range of an integer at scale %d.', $decimal, $scale));
    }

    /**
     * @return numeric-string
     */
    private static function fromMinorUnits(int $minorUnits, int $scale): string
    {
        $sign = $minorUnits < 0 ? '-' : '';
        $digits = str_pad(ltrim((string) $minorUnits, '-'), $scale + 1, '0', STR_PAD_LEFT);

        $decimal = $scale === 0
            ? $sign.$digits
            : $sign.substr($digits, 0, -$scale).'.'.substr($digits, -$scale);

        if (! is_numeric($decimal)) {
            throw ShouldNotHappen::fromMessage(sprintf('The decimal [%s] built from [%d] minor units is not numeric.', $decimal, $minorUnits));
        }

        return $decimal;
    }
}
