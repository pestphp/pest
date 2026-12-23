<?php

declare(strict_types=1);

namespace Pest\Plugins\Parallel\Support;

use PHPUnit\Framework\Test;
use PHPUnit\Framework\TestSuite;

/**
 * @internal
 */
final readonly class ConfiguredOrder
{
    /**
     * @param  array<string, int>  $positionsByFile
     */
    private function __construct(private array $positionsByFile) {}

    public static function fromTestSuite(TestSuite $testSuite): self
    {
        $files = [];

        foreach (self::testsOf($testSuite) as $test) {
            $file = SlowestFirst::fileOf($test::class);

            if ($file !== null) {
                $files[$file] ??= count($files);
            }
        }

        return new self($files);
    }

    /**
     * @template TGroup of non-empty-list<non-empty-string>
     *
     * @param  list<TGroup>  $groups
     * @return list<TGroup>
     */
    public function order(array $groups): array
    {
        usort($groups, fn (array $left, array $right): int => $this->positionOf($left) <=> $this->positionOf($right));

        return $groups;
    }

    /**
     * @param  non-empty-list<non-empty-string>  $group
     */
    private function positionOf(array $group): int
    {
        return min(array_map(fn (string $file): int => $this->positionsByFile[$file] ?? PHP_INT_MAX, $group));
    }

    /**
     * @return iterable<Test>
     */
    private static function testsOf(TestSuite $testSuite): iterable
    {
        foreach ($testSuite->tests() as $test) {
            if ($test instanceof TestSuite) {
                yield from self::testsOf($test);
            } else {
                yield $test;
            }
        }
    }
}
