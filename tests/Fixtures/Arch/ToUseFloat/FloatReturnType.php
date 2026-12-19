<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

final class FloatReturnType
{
    public function rate(int $percent): float
    {
        return $percent / 100;
    }
}
