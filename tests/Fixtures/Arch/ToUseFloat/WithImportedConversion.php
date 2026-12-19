<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

use function Tests\Fixtures\Arch\ToUseFloat\OwnConversion\doubleval;
use function Tests\Fixtures\Arch\ToUseFloat\OwnConversion\floatval;

final class WithImportedConversion
{
    public function amount(string $amount): string
    {
        return floatval($amount).doubleval($amount).\Tests\Fixtures\Arch\ToUseFloat\OwnConversion\floatval($amount);
    }
}
