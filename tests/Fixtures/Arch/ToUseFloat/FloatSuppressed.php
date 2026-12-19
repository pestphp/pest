<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

final class FloatSuppressed
{
    public function rate(): string
    {
        return (string) 0.23; // @pest-arch-ignore-line
    }

    public function share(): string
    {
        // @pest-arch-ignore-next-line
        return (string) 0.5;
    }
}
