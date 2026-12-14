<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

final class FloatAfterSuppressed
{
    public function rate(): string
    {
        return (string) 0.23; // @pest-arch-ignore-line
    }

    public function share(): string
    {
        return (string) 0.5;
    }
}
