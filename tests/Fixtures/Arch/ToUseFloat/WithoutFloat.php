<?php

declare(strict_types=1);

namespace Tests\Fixtures\Arch\ToUseFloat;

const FLOAT = 'decimal';

final class WithoutFloat
{
    public const int FLOAT = 1;

    private string $text = '';

    public function __construct(private readonly object $request, public int $grosze = 0) {}

    public function float(): int
    {
        return self::FLOAT + $this->grosze;
    }

    public function fromRequest(): mixed
    {
        return $this->request->float('amount') ?? $this->request?->float ?? self::callWith(float: 1);
    }

    public function namespaceConstant(): string
    {
        return FLOAT;
    }

    /**
     * @return array<int|string, int|string>
     */
    public function constantAsKey(): array
    {
        return [0, FLOAT => 'value'];
    }

    public function constantInBitwiseOr(): string
    {
        return 'abc' | FLOAT;
    }

    public function &floatval(): string
    {
        return $this->text;
    }

    private static function callWith(int $float): int
    {
        return $float;
    }
}
