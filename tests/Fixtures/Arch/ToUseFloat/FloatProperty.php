<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

final class FloatProperty
{
    public function __construct(public ?float $rate = null) {}
}
