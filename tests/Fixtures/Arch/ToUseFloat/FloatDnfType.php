<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

use Countable;
use Iterator;

final class FloatDnfType
{
    public function count(float|(Countable&Iterator) $value): string
    {
        return gettype($value);
    }
}
