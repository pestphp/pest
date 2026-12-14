<?php

declare(strict_types=1);

namespace Pest\Property;

use Throwable;

/**
 * @internal
 */
final readonly class Counterexample
{
    /**
     * @param  list<int>  $choices
     * @param  list<mixed>  $values
     */
    public function __construct(
        public array $choices,
        public array $values,
        public Throwable $failure,
    ) {}
}
