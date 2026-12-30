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
     */
    public function __construct(
        public array $choices,
        public Throwable $failure,
        public string $origin,
    ) {}
}
