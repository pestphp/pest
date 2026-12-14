<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

final class WithoutFloat
{
    public const int FLOAT = 1;

    public function __construct(private readonly object $request, public int $grosze = 0) {}

    public function float(): int
    {
        return self::FLOAT + $this->grosze;
    }

    public function fromRequest(): mixed
    {
        return $this->request->float('amount') ?? $this->request?->float ?? self::callWith(float: 1);
    }

    private static function callWith(int $float): int
    {
        return $float;
    }
}
