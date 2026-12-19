<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

final class FloatConversion
{
    public function rate(string $rate): string
    {
        return (string) floatval($rate);
    }
}
