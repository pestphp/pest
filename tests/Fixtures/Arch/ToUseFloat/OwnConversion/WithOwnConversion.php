<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat\OwnConversion;

function floatval(string $value): string
{
    return $value;
}

function doubleval(string $value): string
{
    return $value;
}

final class WithOwnConversion
{
    public function amount(string $amount): string
    {
        return floatval($amount).doubleval($amount);
    }
}
