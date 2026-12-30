<?php

declare(strict_types=1);

namespace Pest\Property;

use Random\Randomizer;

/**
 * @internal
 */
final class Choices
{
    private const int MAXIMUM_CHOICES = 8192;

    /**
     * @var list<int>
     */
    private array $recorded = [];

    /**
     * @param  list<int>  $prefix
     */
    private function __construct(
        private readonly ?Randomizer $randomizer,
        private readonly array $prefix,
    ) {}

    public static function random(Randomizer $randomizer): self
    {
        return new self($randomizer, []);
    }

    /**
     * @param  list<int>  $choices
     */
    public static function replay(array $choices): self
    {
        return new self(null, $choices);
    }

    /**
     * @return list<int>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    public function draw(int $maximum): int
    {
        $index = $this->claimIndex();

        $choice = match (true) {
            $index < count($this->prefix) => min($this->prefix[$index], $maximum),
            $this->randomizer instanceof Randomizer => $this->drawBiased($this->randomizer, $maximum),
            default => 0,
        };

        return $this->recorded[] = $choice;
    }

    public function flip(float $probabilityOfTrue): bool
    {
        $index = $this->claimIndex();

        $choice = match (true) {
            $index < count($this->prefix) => min($this->prefix[$index], 1),
            $this->randomizer instanceof Randomizer => $this->randomizer->nextFloat() < $probabilityOfTrue ? 1 : 0,
            default => 0,
        };

        return ($this->recorded[] = $choice) === 1;
    }

    private function claimIndex(): int
    {
        $index = count($this->recorded);

        if ($index >= self::MAXIMUM_CHOICES) {
            throw new Rejection('The generators drew more than '.self::MAXIMUM_CHOICES.' choices for one example: lower the sizes of the generators.');
        }

        return $index;
    }

    private function drawBiased(Randomizer $randomizer, int $maximum): int
    {
        $roll = $randomizer->getInt(0, 99);

        return match (true) {
            $roll < 5 => 0,
            $roll < 10 => $maximum,
            $roll < 25 => $randomizer->getInt(0, min($maximum, 16)),
            default => $randomizer->getInt(0, $maximum),
        };
    }
}
