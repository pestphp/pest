<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

final class FloatInSwitch
{
    public function compare(string $rate): string
    {
        switch ($rate) {
            case floatval($rate):
                return 'same';
            default:
                return 'different';
        }
    }
}
