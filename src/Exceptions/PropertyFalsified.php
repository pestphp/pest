<?php

declare(strict_types=1);

namespace Pest\Exceptions;

use Closure;
use Pest\Property\Counterexample;
use Pest\Support\Exporter;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;
use ReflectionFunction;
use Throwable;

final class PropertyFalsified extends AssertionFailedError
{
    /**
     * @param  list<mixed>  $values
     */
    public function __construct(Counterexample $counterexample, array $values, Closure $property, int $passed, int $shrinks, public readonly int $seed)
    {
        parent::__construct(implode("\n\n", [
            $this->failure($counterexample->failure),
            sprintf(
                "Counterexample after %d passing %s and %d %s:\n%s",
                $passed,
                $passed === 1 ? 'example' : 'examples',
                $shrinks,
                $shrinks === 1 ? 'shrink' : 'shrinks',
                $this->arguments($values, $property),
            ),
            sprintf('Reproduce it with ->seed(%d).', $seed),
        ]), 0, $counterexample->failure);
    }

    private function failure(Throwable $failure): string
    {
        $comparison = $failure instanceof ExpectationFailedException ? $failure->getComparisonFailure() : null;

        return rtrim($failure->getMessage().$comparison?->toString());
    }

    /**
     * @param  list<mixed>  $values
     */
    private function arguments(array $values, Closure $property): string
    {
        $parameters = new ReflectionFunction($property)->getParameters();
        $exporter = Exporter::default();
        $lines = [];

        foreach ($values as $position => $value) {
            $name = isset($parameters[$position]) && ! $parameters[$position]->isVariadic()
                ? '$'.$parameters[$position]->getName()
                : '#'.$position;

            $lines[] = sprintf('  %s = %s', $name, str_replace("\n", "\n  ", $exporter->export($value)));
        }

        return implode("\n", $lines);
    }
}
