<?php

it('can access methods', function (): void {
    expect(new HasMethods)
        ->name()->toBeString()->toEqual('Has Methods');
});

it('can access multiple methods', function (): void {
    expect(new HasMethods)
        ->name()->toBeString()->toEqual('Has Methods')
        ->quantity()->toBeInt()->toEqual(20);
});

it('works with not', function (): void {
    expect(new HasMethods)
        ->name()->not->toEqual('world')->toEqual('Has Methods')
        ->quantity()->toEqual(20)->not()->toEqual('bar')->not->toBeNull;
});

it('can accept arguments', function (): void {
    expect(new HasMethods)
        ->multiply(5, 4)->toBeInt->toEqual(20);
});

it('works with each', function (): void {
    expect(new HasMethods)
        ->attributes()->toBeArray->each->not()->toBeNull
        ->attributes()->each(function ($attribute): void {
            $attribute->not->toBeNull();
        });
});

it('works inside of each', function (): void {
    expect(new HasMethods)
        ->books()->each(function ($book): void {
            $book->title->not->toBeNull->cost->toBeGreaterThan(19);
        });
});

it('works with sequence', function (): void {
    expect(new HasMethods)
        ->books()->sequence(
            function ($book): void {
                $book->title->toEqual('Foo')->cost->toEqual(20);
            },
            function ($book): void {
                $book->title->toEqual('Bar')->cost->toEqual(30);
            },
        );
});

it('can compose complex expectations', function (): void {
    expect(new HasMethods)
        ->name()->toEqual('Has Methods')->not()->toEqual('bar')
        ->quantity()->not->toEqual('world')->toEqual(20)->toBeInt
        ->multiply(3, 4)->not->toBeString->toEqual(12)
        ->attributes()->toBeArray()
        ->books()->toBeArray->each->not->toBeEmpty
        ->books()->sequence(
            function ($book): void {
                $book->title->toEqual('Foo')->cost->toEqual(20);
            },
            function ($book): void {
                $book->title->toEqual('Bar')->cost->toEqual(30);
            },
        );
});

it('can handle nested method calls', function (): void {
    expect(new HasMethods)
        ->newInstance()->newInstance()->name()->toEqual('Has Methods')->toBeString()
        ->newInstance()->name()->toEqual('Has Methods')->not->toBeInt
        ->name()->toEqual('Has Methods')
        ->books()->each->toBeArray();
});

it('works with higher order tests')
    ->expect(new HasMethods)
    ->newInstance()->newInstance()->name()->toEqual('Has Methods')->toBeString()
    ->newInstance()->name()->toEqual('Has Methods')->not->toBeArray
    ->name()->toEqual('Has Methods')
    ->books()->each->toBeArray;

it('can use the scoped method to lock into the given level for expectations', function (): void {
    expect(new HasMethods)
        ->attributes()->scoped(fn ($attributes) => $attributes
        ->name->toBe('Has Methods')
        ->quantity->toBe(20)
        )
        ->name()->toBeString()->toBe('Has Methods')
        ->newInstance()->newInstance()->scoped(fn ($instance) => $instance
        ->name()->toBe('Has Methods')
        ->quantity()->toBe(20)
        ->attributes()->scoped(fn ($attributes) => $attributes
        ->name->toBe('Has Methods')
        ->quantity->toBe(20)
        )
        );
});

it('works consistently with the json expectation method', function (): void {
    expect(new HasMethods)
        ->jsonString()->json()->id->toBe(1)
        ->jsonString()->json()->name->toBe('Has Methods')->toBeString()
        ->jsonString()->json()->quantity->toBe(20)->toBeInt();
});

class HasMethods
{
    public function jsonString(): string
    {
        return '{ "id": 1, "name": "Has Methods", "quantity": 20 }';
    }

    public function name(): string
    {
        return 'Has Methods';
    }

    public function quantity(): int
    {
        return 20;
    }

    public function multiply($x, $y): int|float
    {
        return $x * $y;
    }

    public function attributes(): array
    {
        return [
            'name' => $this->name(),
            'quantity' => $this->quantity(),
        ];
    }

    /**
     * @return array<int, array<string, int|string>>
     */
    public function books(): array
    {
        return [
            [
                'title' => 'Foo',
                'cost' => 20,
            ],
            [
                'title' => 'Bar',
                'cost' => 30,
            ],
        ];
    }

    public function newInstance(): static
    {
        return new static;
    }
}
