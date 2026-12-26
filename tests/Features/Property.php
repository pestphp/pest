<?php

declare(strict_types=1);

use Pest\Exceptions\InvalidArgumentException;
use Pest\Exceptions\PropertyFalsified;
use Pest\Exceptions\PropertyUnsatisfiable;
use Pest\Property\Choices;
use Pest\Property\Counterexample;
use Pest\Property\Gen;
use Pest\Property\Shrinker;
use Pest\Property\Verdict;
use PHPUnit\Framework\ExpectationFailedException;

function falsify(Closure $check): PropertyFalsified
{
    try {
        $check();
    } catch (PropertyFalsified $falsified) {
        return $falsified;
    }

    throw new RuntimeException('The property was not falsified.');
}

it('passes when each example holds', function (): void {
    forAll(Gen::integers(-1000, 1000), Gen::integers(-1000, 1000))
        ->check(fn (int $a, int $b) => expect($a + $b)->toBe($b + $a));
});

it('accepts a property that returns true', function (): void {
    forAll(Gen::booleans())->check(fn (bool $value): bool => $value !== null);
});

it('fails when the property returns false', function (): void {
    forAll(Gen::integers(0, 10))->seed(1)->runs(50)->check(fn (int $value): bool => $value < 10);
})->throws(PropertyFalsified::class, 'The property returned false.');

it('shrinks an integer to the smallest counterexample', function (): void {
    $falsified = falsify(fn () => forAll(Gen::integers())->seed(1)->check(fn (int $number): bool => $number < 1000));

    expect($falsified->getMessage())->toContain('$number = 1000');
});

it('shrinks a negative integer toward zero', function (): void {
    $falsified = falsify(fn () => forAll(Gen::integers(-10_000, 10_000))->seed(1)->check(fn (int $number): bool => $number > -50));

    expect($falsified->getMessage())->toContain('$number = -50');
});

it('shrinks a list to the shortest counterexample', function (): void {
    $falsified = falsify(fn () => forAll(Gen::lists(Gen::integers(0, 1000)))
        ->seed(1)
        ->check(fn (array $amounts): bool => array_sum($amounts) < 100));

    expect($falsified->getMessage())->toContain("\$amounts = Array &0 [\n      0 => 100,\n  ]");
});

it('shrinks each argument', function (): void {
    $falsified = falsify(fn () => forAll(Gen::integers(0, 1000), Gen::strings())
        ->seed(1)
        ->check(fn (int $count, string $text): bool => $count < 10 || strlen($text) < 3));

    expect($falsified->getMessage())
        ->toContain('$count = 10')
        ->toContain("\$text = 'aaa'");
});

it('keeps the message of the original failure', function (): void {
    $falsified = falsify(fn () => forAll(Gen::integers(0, 100))
        ->seed(1)
        ->check(fn (int $number) => expect($number)->toBeLessThan(50)));

    expect($falsified->getMessage())
        ->toStartWith('Failed asserting that 50 is less than 50.')
        ->toContain('$number = 50')
        ->and($falsified->getPrevious())->toBeInstanceOf(ExpectationFailedException::class);
});

it('treats an exception as a failure', function (): void {
    $falsified = falsify(fn () => forAll(Gen::integers(0, 100))
        ->seed(1)
        ->check(fn (int $divisor): int => intdiv(100, $divisor)));

    expect($falsified->getMessage())->toContain('$divisor = 0')
        ->and($falsified->getPrevious())->toBeInstanceOf(DivisionByZeroError::class);
});

it('reproduces the same counterexample with the same seed', function (): void {
    $property = fn (array $items): bool => count(array_unique($items)) === count($items);
    $first = falsify(fn () => forAll(Gen::lists(Gen::integers(0, 20)))->seed(42)->check($property));
    $second = falsify(fn () => forAll(Gen::lists(Gen::integers(0, 20)))->seed(42)->check($property));

    expect($first->getMessage())->toBe($second->getMessage())
        ->toContain('->seed(42)')
        ->and($first->seed)->toBe(42);
});

it('runs the property the given number of times', function (): void {
    $runs = 0;

    forAll(Gen::integers())->runs(37)->check(function (int $number) use (&$runs): void {
        $runs++;
    });

    expect($runs)->toBe(37);
});

it('rejects a number of runs less than one', function (): void {
    forAll(Gen::integers())->runs(0);
})->throws(InvalidArgumentException::class, 'The number of runs [0] is less than 1.');

it('gives up when a filter rejects each value', function (): void {
    forAll(Gen::integers(0, 10)->filter(fn (int $number): bool => $number > 10))
        ->check(fn (int $number): bool => true);
})->throws(PropertyUnsatisfiable::class, 'The filter rejected 100 values in a row: loosen the filter of a generator.');

it('gives the reason when an example draws too many choices', function (): void {
    forAll(Gen::strings(8193, 8193))->runs(1)->check(fn (string $text): bool => true);
})->throws(PropertyUnsatisfiable::class, 'choices for one example: lower the sizes of the generators.');

it('rejects a property that is a generator', function (): void {
    forAll(Gen::integers())->check(function (int $number): Generator {
        yield $number;
    });
})->throws(InvalidArgumentException::class, 'The property returned a Generator.');

it('rejects a property that returns a generator of another function', function (): void {
    $checks = function (int $number): Generator {
        expect($number)->toBeLessThan(0);

        yield $number;
    };

    forAll(Gen::integers(0, 10))->check(fn (int $number): Generator => $checks($number));
})->throws(InvalidArgumentException::class, 'The property returned a Generator.');

it('reports the arguments before a property changes them by reference', function (): void {
    $falsified = falsify(fn () => forAll(Gen::constant([1, 0]))->check(function (array &$items): bool {
        $original = $items;
        sort($items);

        return $original === $items;
    }));

    expect($falsified->getMessage())->toContain("0 => 1,\n      1 => 0,");
});

it('reports the arguments that the property received before it changed an object', function (): void {
    $falsified = falsify(fn () => forAll(Gen::integers(0, 100)->map(fn (int $amount): stdClass => (object) ['amount' => $amount]))
        ->seed(1)
        ->check(function (stdClass $payment): bool {
            $payment->amount = -1;

            return false;
        }));

    expect($falsified->getMessage())->toContain("'amount' => 0")->not->toContain('-1');
});

it('gives each run its own copy of an object that a generator holds', function (Closure $generator): void {
    $account = new ArrayObject;

    forAll($generator($account))->runs(10)->check(function (ArrayObject $received) use ($account): void {
        expect($received)->toBeEmpty()->not->toBe($account);

        $received->append('payment');
    });

    expect($account)->toBeEmpty();
})->with([
    'constant' => [fn (ArrayObject $account): mixed => Gen::constant($account)],
    'elements' => [fn (ArrayObject $account): mixed => Gen::elements($account)],
]);

it('reports the original object when the property changed a constant', function (): void {
    $falsified = falsify(fn () => forAll(Gen::constant(new ArrayObject(['net' => 100])))->check(function (ArrayObject $invoice): bool {
        $invoice['net'] = -1;

        return false;
    }));

    expect($falsified->getMessage())->toContain("'net' => 100")->not->toContain('-1');
});

it('keeps an enum case as the same instance', function (): void {
    forAll(Gen::elements(Verdict::Passed))->runs(3)->check(fn (Verdict $verdict) => expect($verdict)->toBe(Verdict::Passed));
});

it('shrinks only to a counterexample with the original failure', function (): void {
    $falsified = falsify(fn () => forAll(Gen::integers(0, 1000))
        ->seed(1)
        ->check(fn (int $divisor) => expect(intdiv(1000, $divisor))->toBeGreaterThan(20)));

    expect($falsified->getMessage())->toStartWith('Failed asserting that 20 is greater than 20.')
        ->toContain('$divisor = 48')
        ->and($falsified->getPrevious())->toBeInstanceOf(ExpectationFailedException::class);
});

it('does not shrink to a failure from another origin', function (): void {
    $attempt = fn (Choices $choices): Counterexample => $choices->draw(1000) >= 500
        ? new Counterexample($choices->recorded(), new RuntimeException('large'), 'line 10')
        : new Counterexample($choices->recorded(), new RuntimeException('small'), 'line 11');

    $best = new Shrinker($attempt, new Counterexample([700], new RuntimeException('large'), 'line 10'))->shrink();

    expect($best->choices)->toBe([500])
        ->and($best->failure->getMessage())->toBe('large');
});

it('keeps the counterexample when a shrink probe skips the test', function (): void {
    $falsified = falsify(fn () => forAll(Gen::integers(0, 1))->seed(6)->check(function (int $number): bool {
        if ($number === 0) {
            $this->markTestSkipped('zero is out of scope');
        }

        return false;
    }));

    expect($falsified->getMessage())->toContain('$number = 1');
});

it('keeps the counterexample when a generator throws during shrinking', function (): void {
    $falsified = falsify(fn () => forAll(Gen::integers(0, 1)->map(fn (int $divisor): int => intdiv(1, $divisor)))
        ->seed(6)
        ->check(fn (int $quotient): bool => false));

    expect($falsified->getMessage())->toContain('$quotient = 1');
});

it('keeps shrinking after a replay that is not simpler', function (): void {
    $value = Gen::oneOf(Gen::shape([Gen::booleans(), Gen::booleans()]), Gen::constant('one'), Gen::constant('two'));

    $falsified = falsify(fn () => forAll($value)->seed(2)->check(fn (array|string $value): bool => false));

    expect($falsified->getMessage())->toContain("\$value = 'one'");
});

it('generates integers inside the bounds', function (int $min, int $max): void {
    forAll(Gen::integers($min, $max))->check(fn (int $number) => expect($number)->toBeGreaterThanOrEqual($min)->toBeLessThanOrEqual($max));
})->with([
    'positive' => [5, 17],
    'negative' => [-17, -5],
    'mixed' => [-3, 3],
    'single' => [7, 7],
    'full range' => [PHP_INT_MIN, PHP_INT_MAX],
]);

it('rejects integer bounds in the wrong order', function (): void {
    Gen::integers(5, 1);
})->throws(InvalidArgumentException::class, 'The minimum [5] is greater than the maximum [1].');

it('generates decimals with the exact scale inside the bounds', function (): void {
    forAll(Gen::decimals('-100.05', '250.50'))
        ->check(fn (string $amount) => expect($amount)
            ->toMatch('/^-?\d+\.\d{2}$/')
            ->and((float) $amount)->toBeGreaterThanOrEqual(-100.05)->toBeLessThanOrEqual(250.50));
});

it('generates decimals at scale zero', function (): void {
    forAll(Gen::decimals('-3', '3', 0))->check(fn (string $amount) => expect($amount)->toBeIn(['-3', '-2', '-1', '0', '1', '2', '3']));
});

it('shrinks a decimal to the smallest amount that fails', function (): void {
    $falsified = falsify(fn () => forAll(Gen::decimals('0.00', '10000.00'))
        ->seed(1)
        ->check(fn (string $amount): bool => (int) round((float) $amount * 100) < 1999));

    expect($falsified->getMessage())->toContain("\$amount = '19.99'");
});

it('rejects a bound that no integer can hold at the scale', function (): void {
    Gen::decimals('1', '2', 19);
})->throws(InvalidArgumentException::class, 'The bound [1] is outside the range of an integer at scale 19.');

it('accepts the largest scale', function (string $bound): void {
    forAll(Gen::decimals($bound, $bound, 19))->runs(1)->check(fn (string $amount) => expect($amount)->toBe($bound));
})->with([
    'zero' => ['0.0000000000000000000'],
    'smallest step' => ['0.0000000000000000001'],
    'largest amount' => ['0.9223372036854775807'],
]);

it('rejects a scale outside 0 to 19', function (int $scale): void {
    expect(fn () => Gen::decimals('0', '0', $scale))->toThrow(InvalidArgumentException::class, "Gen::decimals() needs a scale from 0 to 19, and the scale is [{$scale}].");
})->with([
    'negative' => [-1],
    'one more than the largest' => [20],
    'largest integer' => [PHP_INT_MAX],
]);

it('rejects a decimal bound that is not a number', function (string $bound, string $message): void {
    expect(fn () => Gen::decimals($bound, '10.00'))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'text' => ['ten', 'The bound [ten] is not a decimal number, such as "-12.50".'],
    'too precise' => ['1.005', 'The bound [1.005] has more than 2 decimal places.'],
    'too large' => ['99999999999999999999', 'The bound [99999999999999999999] is outside the range of an integer at scale 2.'],
]);

it('generates strings from the alphabet inside the length bounds', function (): void {
    forAll(Gen::strings(2, 5, 'ąćęłńóśźż'))
        ->check(fn (string $text) => expect(mb_strlen($text))->toBeBetween(2, 5)
            ->and($text)->toMatch('/^[ąćęłńóśźż]+$/u'));
});

it('rejects an empty alphabet', function (): void {
    Gen::strings(alphabet: '');
})->throws(InvalidArgumentException::class, 'Gen::strings() needs an alphabet of valid UTF-8 with one character or more.');

it('generates lists inside the size bounds', function (): void {
    forAll(Gen::lists(Gen::booleans(), 3, 6))->check(fn (array $items) => expect($items)->toBeList()->and(count($items))->toBeBetween(3, 6));
});

it('picks one of the given values', function (): void {
    forAll(Gen::elements('PLN', 'EUR', 'CZK'))->check(fn (string $currency) => expect($currency)->toBeIn(['PLN', 'EUR', 'CZK']));
});

it('picks one of the given generators', function (): void {
    forAll(Gen::oneOf(Gen::constant('none'), Gen::integers(1, 3)))->check(fn (string|int $value) => expect($value)->toBeIn(['none', 1, 2, 3]));
});

it('rejects an empty choice', function (Closure $choose, string $message): void {
    expect($choose)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'elements' => [fn () => Gen::elements(), 'Gen::elements() needs one value or more.'],
    'generators' => [fn () => Gen::oneOf(), 'Gen::oneOf() needs one generator or more.'],
]);

it('generates an array of a fixed shape', function (): void {
    forAll(Gen::shape(['currency' => Gen::elements('PLN', 'EUR'), 'net' => Gen::decimals('0.00', '999.99')]))
        ->check(fn (array $line) => expect($line)->toHaveKeys(['currency', 'net']));
});

it('maps and binds generated values', function (): void {
    $sizedList = Gen::integers(1, 5)->bind(fn (int $size) => Gen::lists(Gen::constant($size), $size, $size));

    forAll($sizedList, Gen::integers(0, 9)->map(fn (int $digit): string => (string) $digit))
        ->check(fn (array $items, string $digit) => expect($items)->toHaveCount($items[0])
            ->and($digit)->toMatch('/^\d$/'));
});
