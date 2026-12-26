<?php

declare(strict_types=1);

namespace Pest\Property;

use Closure;
use Generator;
use Pest\Exceptions\InvalidArgumentException;
use Pest\Exceptions\PropertyFalsified;
use Pest\Exceptions\PropertyUnsatisfiable;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\IncompleteTest;
use PHPUnit\Framework\SkippedTest;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use ReflectionFunction;
use Throwable;

final class Property
{
    private const int REJECTIONS_PER_RUN = 10;

    private int $runs = 100;

    private ?int $seed = null;

    /**
     * @param  list<Arbitrary<mixed>>  $arbitraries
     */
    public function __construct(private readonly array $arbitraries) {}

    public function runs(int $runs): self
    {
        if ($runs < 1) {
            throw new InvalidArgumentException(sprintf('The number of runs [%d] is less than 1.', $runs));
        }

        $this->runs = $runs;

        return $this;
    }

    public function seed(int $seed): self
    {
        $this->seed = $seed;

        return $this;
    }

    public function check(Closure $property): void
    {
        $seed = $this->seed ?? random_int(0, PHP_INT_MAX);
        $randomizer = new Randomizer(new Xoshiro256StarStar($seed));
        $passed = 0;
        $rejected = 0;

        while ($passed < $this->runs) {
            $result = $this->attempt(Choices::random($randomizer), $property);

            if ($result instanceof Counterexample) {
                $shrinker = new Shrinker(fn (Choices $choices): Verdict|Counterexample => $this->probe($choices, $property), $result);
                $counterexample = $shrinker->shrink();

                throw new PropertyFalsified($counterexample, $this->values(Choices::replay($counterexample->choices)), $property, $passed, $shrinker->improvements(), $seed);
            }

            if ($result instanceof Rejection) {
                if (++$rejected > $this->runs * self::REJECTIONS_PER_RUN) {
                    throw new PropertyUnsatisfiable($passed, $rejected, $result->getMessage(), $seed);
                }

                continue;
            }

            $passed++;
        }
    }

    private function attempt(Choices $choices, Closure $property): Verdict|Rejection|Counterexample
    {
        try {
            $arguments = $this->values($choices);
        } catch (Rejection $rejection) {
            return $rejection;
        }

        try {
            $result = $property(...$arguments);

            if ($result instanceof Generator) {
                throw new InvalidArgumentException('The property returned a Generator. Remove [yield] from the property, because Pest runs no body of a Generator.');
            }

            if (is_bool($result)) {
                Assert::assertTrue($result, 'The property returned false.');
            }
        } catch (SkippedTest|IncompleteTest|InvalidArgumentException $signal) {
            throw $signal;
        } catch (Throwable $failure) {
            return new Counterexample($choices->recorded(), $failure, $this->origin($failure, $property));
        }

        return Verdict::Passed;
    }

    /**
     * @return list<mixed>
     */
    private function values(Choices $choices): array
    {
        return array_map(fn (Arbitrary $arbitrary): mixed => $arbitrary->generate($choices), $this->arbitraries);
    }

    private function origin(Throwable $failure, Closure $property): string
    {
        $file = new ReflectionFunction($property)->getFileName();
        $frames = [['file' => $failure->getFile(), 'line' => $failure->getLine()], ...$failure->getTrace()];

        foreach ($frames as $frame) {
            if (($frame['file'] ?? null) === $file) {
                return sprintf('%s at line %d', $failure::class, $frame['line'] ?? 0);
            }
        }

        return sprintf('%s in %s at line %d', $failure::class, $failure->getFile(), $failure->getLine());
    }

    private function probe(Choices $choices, Closure $property): Verdict|Counterexample
    {
        try {
            $result = $this->attempt($choices, $property);
        } catch (Throwable) {
            return Verdict::Rejected;
        }

        return $result instanceof Rejection ? Verdict::Rejected : $result;
    }
}
