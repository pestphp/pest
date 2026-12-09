<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;

test('passes arrays', function (): void {
    expect([1, 2, 42])->toContainEqual('42');
});

test('passes arrays with multiple needles', function (): void {
    expect([1, 2, 42])->toContainEqual('42', '2');
});

test('failures', function (): void {
    expect([1, 2, 42])->toContainEqual('3');
})->throws(ExpectationFailedException::class);

test('failures with multiple needles (all failing)', function (): void {
    expect([1, 2, 42])->toContainEqual('3', '4');
})->throws(ExpectationFailedException::class);

test('failures with multiple needles (some failing)', function (): void {
    expect([1, 2, 42])->toContainEqual('1', '3', '4');
})->throws(ExpectationFailedException::class);

test('not failures', function (): void {
    expect([1, 2, 42])->not->toContainEqual('42');
})->throws(ExpectationFailedException::class);

test('not failures with multiple needles (all failing)', function (): void {
    expect([1, 2, 42])->not->toContainEqual('42', '2');
})->throws(ExpectationFailedException::class);

test('not failures with multiple needles (some failing)', function (): void {
    expect([1, 2, 42])->not->toContainEqual('42', '1');
})->throws(ExpectationFailedException::class);

test('not passes with multiple needles', function (): void {
    expect([1, 2, 42])->not->toContainEqual('3', '4');
});

test('not failures with multiple needles (one failing)', function (): void {
    expect([1, 2, 42])->not->toContainEqual('3', '42');
})->throws(ExpectationFailedException::class, "not to contain equal '42'");

test('not failures without needles', function (): void {
    expect([1, 2, 42])->not->toContainEqual();
})->throws(ExpectationFailedException::class, 'not to contain equal .');
