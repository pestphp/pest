<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

use function floatval as toFloat;

final class FloatAlias
{
    public function rate(string $rate): string
    {
        return (string) toFloat($rate);
    }
}
