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
