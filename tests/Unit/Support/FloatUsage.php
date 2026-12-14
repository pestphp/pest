<?php

declare(strict_types=1);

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
