<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;

test('pass', function (): void {
    expect('abc')->toBeSnakeCase()
        ->and('abc_def')->toBeSnakeCase()
        ->and('abc-def')->not->toBeSnakeCase()
        ->and('abcDef')->not->toBeSnakeCase()
        ->and('AbcDef')->not->toBeSnakeCase();
});

test('pass with digits', function (): void {
    expect('address_line_1')->toBeSnakeCase()
        ->and('sha256')->toBeSnakeCase()
        ->and('1st_line')->not->toBeSnakeCase()
        ->and('line_1A')->not->toBeSnakeCase();
});

test('failures', function (): void {
    expect('Abc')->toBeSnakeCase();
})->throws(ExpectationFailedException::class);

test('failures with custom message', function (): void {
    expect('Abc')->toBeSnakeCase('oh no!');
})->throws(ExpectationFailedException::class, 'oh no!');

test('not failures', function (): void {
    expect('abc_def')->not->toBeSnakeCase();
})->throws(ExpectationFailedException::class);
