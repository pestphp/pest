<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

final class FloatInFirstClass
{
    public function rate(): string
    {
        return (string) 0.23;
    }
}

final class CentsAfterFloatInFirstClass
{
    public int $cents = 0;
}
