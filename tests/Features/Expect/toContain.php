<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;

test('passes strings', function (): void {
    expect('Nuno')->toContain('Nu');
});

test('passes strings with multiple needles', function (): void {
    expect('Nuno')->toContain('Nu', 'no');
});

test('passes arrays', function (): void {
    expect([1, 2, 42])->toContain(42);
});

test('passes arrays with multiple needles', function (): void {
    expect([1, 2, 42])->toContain(42, 2);
});

test('passes with array needles', function (): void {
    expect([[1, 2, 3], 2, 42])->toContain(42, [1, 2, 3]);
});

test('failures', function (): void {
    expect([1, 2, 42])->toContain(3);
})->throws(ExpectationFailedException::class);

test('failures with multiple needles (all failing)', function (): void {
    expect([1, 2, 42])->toContain(3, 4);
})->throws(ExpectationFailedException::class);

test('failures with multiple needles (some failing)', function (): void {
    expect([1, 2, 42])->toContain(1, 3, 4);
})->throws(ExpectationFailedException::class);

test('not failures', function (): void {
    expect([1, 2, 42])->not->toContain(42);
})->throws(ExpectationFailedException::class);

test('not failures with multiple needles (all failing)', function (): void {
    expect([1, 2, 42])->not->toContain(42, 2);
})->throws(ExpectationFailedException::class);

test('not failures with multiple needles (some failing)', function (): void {
    expect([1, 2, 42])->not->toContain(42, 1);
})->throws(ExpectationFailedException::class);

test('not passes with multiple needles', function (): void {
    expect([1, 2, 42])->not->toContain(3, 4);
});

test('not failures with multiple needles (one failing)', function (): void {
    expect([1, 2, 42])->not->toContain(3, 42);
})->throws(ExpectationFailedException::class, 'not to contain 42');

test('not failures with multiple needles on strings (one failing)', function (): void {
    expect('Nuno')->not->toContain('zz', 'Nu');
})->throws(ExpectationFailedException::class, "not to contain 'Nu'");

test('not failures without needles', function (): void {
    expect([1, 2, 42])->not->toContain();
})->throws(ExpectationFailedException::class, 'not to contain .');
