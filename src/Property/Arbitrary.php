<?php

declare(strict_types=1);

namespace Pest\Property;

use Closure;

/**
 * @template-covariant TValue
 */
final readonly class Arbitrary
{
    private const int MAXIMUM_FILTER_ATTEMPTS = 100;

    /**
     * @param  Closure(Choices): TValue  $generator
     */
    public function __construct(private Closure $generator) {}

    /**
     * @internal
     *
     * @return TValue
     */
    public function generate(Choices $choices): mixed
    {
        return ($this->generator)($choices);
    }

    /**
     * @template TMapped
     *
     * @param  Closure(TValue): TMapped  $transform
     * @return self<TMapped>
     */
    public function map(Closure $transform): self
    {
        return new self(fn (Choices $choices): mixed => $transform($this->generate($choices)));
    }

    /**
     * @param  Closure(TValue): bool  $predicate
     * @return self<TValue>
     */
    public function filter(Closure $predicate): self
    {
        return new self(function (Choices $choices) use ($predicate): mixed {
            for ($attempt = 0; $attempt < self::MAXIMUM_FILTER_ATTEMPTS; $attempt++) {
                $value = $this->generate($choices);

                if ($predicate($value)) {
                    return $value;
                }
            }

            throw new Rejection('The filter rejected '.self::MAXIMUM_FILTER_ATTEMPTS.' values in a row: loosen the filter of a generator.');
        });
    }

    /**
     * @template TBound
     *
     * @param  Closure(TValue): self<TBound>  $next
     * @return self<TBound>
     */
    public function bind(Closure $next): self
    {
        return new self(fn (Choices $choices): mixed => $next($this->generate($choices))->generate($choices));
    }
}
