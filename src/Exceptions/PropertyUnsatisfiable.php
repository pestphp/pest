<?php

declare(strict_types=1);

namespace Pest\Exceptions;

use PHPUnit\Framework\AssertionFailedError;

final class PropertyUnsatisfiable extends AssertionFailedError
{
    public function __construct(int $passed, int $rejected, string $lastReason, public readonly int $seed)
    {
        parent::__construct(sprintf(
            'The generators rejected %d examples and gave %d valid examples. %s Reproduce it with ->seed(%d).',
            $rejected,
            $passed,
            $lastReason,
            $seed,
        ));
    }
}
