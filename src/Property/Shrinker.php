<?php

declare(strict_types=1);

namespace Pest\Property;

use Closure;

/**
 * @internal
 */
final class Shrinker
{
    private const array CHUNK_SIZES = [8, 4, 2, 1];

    private int $attempts = 0;

    private int $improvements = 0;

    /**
     * @param  Closure(Choices): (Verdict|Counterexample)  $attempt
     */
    public function __construct(
        private readonly Closure $attempt,
        private Counterexample $best,
        private readonly int $maximumAttempts = 1000,
    ) {}

    public function shrink(): Counterexample
    {
        do {
            $previous = $this->best->choices;

            $this->deleteChunks();
            $this->zeroChunks();
            $this->reduceEachChoice();
            $this->sortChunks();
            $this->redistributePairs();
        } while ($previous !== $this->best->choices && $this->hasBudget());

        return $this->best;
    }

    public function improvements(): int
    {
        return $this->improvements;
    }

    private function deleteChunks(): void
    {
        foreach (self::CHUNK_SIZES as $size) {
            for ($index = count($this->best->choices) - $size; $index >= 0; $index--) {
                $choices = $this->best->choices;

                if ($index + $size > count($choices)) {
                    continue;
                }

                array_splice($choices, $index, $size);

                if ($this->consider($choices) || $index === 0 || $choices[$index - 1] === 0) {
                    continue;
                }

                $choices[$index - 1]--;
                $this->consider($choices);
            }
        }
    }

    private function zeroChunks(): void
    {
        foreach (self::CHUNK_SIZES as $size) {
            for ($index = count($this->best->choices) - $size; $index >= 0; $index--) {
                $choices = $this->best->choices;

                if ($index + $size > count($choices)) {
                    continue;
                }

                array_splice($choices, $index, $size, array_fill(0, $size, 0));
                $this->consider($choices);
            }
        }
    }

    private function reduceEachChoice(): void
    {
        for ($index = count($this->best->choices) - 1; $index >= 0; $index--) {
            if ($index < count($this->best->choices) && $this->best->choices[$index] > 0) {
                $this->reduceChoice($index);
            }
        }
    }

    private function reduceChoice(int $index): void
    {
        $failing = $this->best->choices[$index];
        $passing = 0;

        if ($this->considerReplacement($index, $passing)) {
            return;
        }

        while ($passing + 1 < $failing) {
            $middle = $passing + intdiv($failing - $passing, 2);

            if ($this->considerReplacement($index, $middle)) {
                $failing = $middle;
            } else {
                $passing = $middle;
            }
        }
    }

    private function considerReplacement(int $index, int $value): bool
    {
        $choices = $this->best->choices;

        if ($index >= count($choices)) {
            return false;
        }

        return $this->consider($this->replaced($choices, [$index => $value]));
    }

    private function sortChunks(): void
    {
        foreach ([8, 4, 2] as $size) {
            for ($index = count($this->best->choices) - $size; $index >= 0; $index--) {
                $choices = $this->best->choices;

                if ($index + $size > count($choices)) {
                    continue;
                }

                $chunk = array_slice($choices, $index, $size);
                sort($chunk);
                array_splice($choices, $index, $size, $chunk);
                $this->consider($choices);
            }
        }
    }

    private function redistributePairs(): void
    {
        foreach ([1, 2] as $gap) {
            for ($index = count($this->best->choices) - $gap - 1; $index >= 0; $index--) {
                if ($index + $gap < count($this->best->choices) && $this->best->choices[$index] > 0) {
                    $this->moveValue($index, $index + $gap);
                }
            }
        }
    }

    private function moveValue(int $from, int $to): void
    {
        $movable = 0;
        $unmovable = $this->best->choices[$from];

        if ($this->considerMove($from, $to, $unmovable)) {
            return;
        }

        while ($movable + 1 < $unmovable) {
            $middle = $movable + intdiv($unmovable - $movable, 2);

            if ($this->considerMove($from, $to, $middle - $movable)) {
                $movable = $middle;
            } else {
                $unmovable = $middle;
            }
        }
    }

    private function considerMove(int $from, int $to, int $amount): bool
    {
        $choices = $this->best->choices;

        if ($to >= count($choices) || $amount > $choices[$from] || $choices[$to] > PHP_INT_MAX - $amount) {
            return false;
        }

        return $this->consider($this->replaced($choices, [
            $from => $choices[$from] - $amount,
            $to => $choices[$to] + $amount,
        ]));
    }

    /**
     * @param  list<int>  $choices
     * @param  array<int, int>  $replacements
     * @return list<int>
     */
    private function replaced(array $choices, array $replacements): array
    {
        foreach ($replacements as $index => $value) {
            array_splice($choices, $index, 1, [$value]);
        }

        return $choices;
    }

    /**
     * @param  list<int>  $choices
     */
    private function consider(array $choices): bool
    {
        if (! $this->isSimpler($choices, $this->best->choices) || ! $this->hasBudget()) {
            return false;
        }

        $this->attempts++;
        $result = ($this->attempt)(Choices::replay($choices));

        if (! $result instanceof Counterexample || $result->origin !== $this->best->origin || ! $this->isSimpler($result->choices, $this->best->choices)) {
            return false;
        }

        $this->best = $result;
        $this->improvements++;

        return true;
    }

    private function hasBudget(): bool
    {
        return $this->attempts < $this->maximumAttempts;
    }

    /**
     * @param  list<int>  $candidate
     * @param  list<int>  $current
     */
    private function isSimpler(array $candidate, array $current): bool
    {
        if (count($candidate) !== count($current)) {
            return count($candidate) < count($current);
        }

        foreach ($candidate as $index => $choice) {
            if ($choice !== $current[$index]) {
                return $choice < $current[$index];
            }
        }

        return false;
    }
}
