<?php

declare(strict_types=1);

use Pest\Arch\Factories\ObjectDescriptionFactory;
use Pest\Support\FloatUsage;

function floatUsageLines(string $source): array
{
    $path = tempnam(sys_get_temp_dir(), 'pest-float-usage-');
    file_put_contents($path, $source);

    try {
        return FloatUsage::lines($path);
    } finally {
        unlink($path);
    }
}

it('ignores a function that a namespaced group import names floatval', function (): void {
    $source = <<<'PHP'
        <?php

        use function Vendor\{doubleval as convertAgain, floatval as convert};

        return convert('1.5');
        PHP;

    expect(floatUsageLines($source))->toBeEmpty();
});

it('finds a call through a global alias', function (): void {
    $source = <<<'PHP'
        <?php

        use function floatval as convert;

        return convert('1');
        PHP;

    expect(floatUsageLines($source))->toBe([5]);
});

it('finds float next to an intersection group on either side', function (): void {
    $source = <<<'PHP'
        <?php

        function first((Countable&Iterator)|float $value): void {}

        function last(): float|(Countable&Iterator) {}
        PHP;

    expect(floatUsageLines($source))->toBe([3, 5]);
});

it('finds a float type after an attribute', function (): void {
    $source = <<<'PHP'
        <?php

        function charge(#[SensitiveParameter] float $amount): void {}
        PHP;

    expect(floatUsageLines($source))->toBe([3]);
});

it('finds a float property that declares no visibility', function (): void {
    $source = <<<'PHP'
        <?php

        abstract class Invoice
        {
            static float $rate;

            static ?float $discount;

            final float $total { get => 1; }

            abstract float $tax { get; }
        }
        PHP;

    expect(floatUsageLines($source))->toBe([5, 7, 9, 11]);
});

it('finds a float return type of each kind of function', function (): void {
    $source = <<<'PHP'
        <?php

        function named(int $value = (1 + 2)): float {}

        function &reference(): float {}

        $closure = function () use ($value): float {};

        $arrow = fn (): float => $value;

        abstract class Invoice
        {
            abstract public function list(): static|float;
        }
        PHP;

    expect(floatUsageLines($source))->toBe([3, 5, 7, 9, 13]);
});

it('ignores a constant with the name FLOAT after a colon', function (): void {
    $source = <<<'PHP'
        <?php

        $type = $isText ? text() : FLOAT;

        $type = $isText ? (text()) : FLOAT;

        $types = [$isText ? text() : FLOAT => 'value'];

        if (isText()): FLOAT; endif;
        PHP;

    expect(floatUsageLines($source))->toBeEmpty();
});

it('ignores a function that a namespaced import names floatval', function (): void {
    $source = <<<'PHP'
        <?php

        namespace App;

        use function Vendor\floatval;
        use function Vendor\{doubleval};

        return floatval('1').doubleval('1');
        PHP;

    expect(floatUsageLines($source))->toBeEmpty();
});

it('finds a conversion function that a global import names', function (): void {
    $source = <<<'PHP'
        <?php

        namespace App;

        use function floatval;
        use function \doubleval as convert, Vendor\round;

        return floatval('1').convert('1');
        PHP;

    expect(floatUsageLines($source))->toBe([8, 8]);
});

it('ignores a qualified call to a namespaced function with a conversion name', function (): void {
    $source = <<<'PHP'
        <?php

        namespace App;

        return Money\floatval('1').\Money\doubleval('1').namespace\floatval('1');
        PHP;

    expect(floatUsageLines($source))->toBeEmpty();
});

it('reads a function import inside a mixed group import', function (): void {
    $source = <<<'PHP'
        <?php

        namespace App;

        use Money\{Amount, function floatval, Doubleval};

        return floatval('1').doubleval('1');
        PHP;

    expect(floatUsageLines($source))->toBe([7]);
});

it('keeps a function import inside the namespace block that declares it', function (): void {
    $source = <<<'PHP'
        <?php

        namespace First {
            return floatval('1');
        }

        namespace Second {
            use function Vendor\floatval;

            return floatval('1');
        }
        PHP;

    expect(floatUsageLines($source))->toBe([4]);
});

it('drops the function imports of a namespace at the next namespace', function (): void {
    $source = <<<'PHP'
        <?php

        namespace First;

        use function Vendor\floatval;

        return floatval('1');

        namespace Second;

        return floatval('1');
        PHP;

    expect(floatUsageLines($source))->toBe([11]);
});

it('finds the declaration with the namespace of the object when two classes share a short name on one line', function (string $class, array $lines): void {
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-float-usage-duplicate.php';
    file_put_contents($path, '<?php namespace PestFloatUsage\First { final class Duplicate { public float $rate = 0.5; } } namespace PestFloatUsage\Second { final class Duplicate { public int $cents = 0; } }');

    try {
        require_once $path;

        $object = ObjectDescriptionFactory::make($path);
        $object->name = $class;
        $object->reflectionClass = new ReflectionClass($class);

        expect(FloatUsage::linesOf($object))->toBe($lines);
    } finally {
        unlink($path);
    }
})->with([
    'the class with float' => ['PestFloatUsage\First\Duplicate', [1, 1]],
    'the class without float' => ['PestFloatUsage\Second\Duplicate', []],
]);
