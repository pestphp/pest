<?php

declare(strict_types=1);

test('error', function (): never {
    throw new Exception('error');
})->skip(! isset($_SERVER['COLLISION_TEST']));

test('success', function (): void {
    expect(true)->toBeTrue();
})->skip(! isset($_SERVER['COLLISION_TEST']));
