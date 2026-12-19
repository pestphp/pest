<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

#[Precision(0.01)]
final class FloatInClassAttribute
{
    public int $cents = 0;
}
