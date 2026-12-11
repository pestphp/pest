<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;

test('pass', function (): void {
    expect('abc')->toBeKebabCase()
        ->and('abc-def')->toBeKebabCase()
        ->and('abc_def')->not->toBeKebabCase()
        ->and('abcDef')->not->toBeKebabCase()
        ->and('AbcDef')->not->toBeKebabCase();
});

test('pass with digits', function (): void {
    expect('address-line-1')->toBeKebabCase()
        ->and('sha256')->toBeKebabCase()
        ->and('1st-line')->not->toBeKebabCase()
        ->and('line-1A')->not->toBeKebabCase();
});

test('failures', function (): void {
    expect('Abc')->toBeKebabCase();
})->throws(ExpectationFailedException::class);

test('failures with custom message', function (): void {
    expect('Abc')->toBeKebabCase('oh no!');
})->throws(ExpectationFailedException::class, 'oh no!');

test('not failures', function (): void {
    expect('abc-def')->not->toBeKebabCase();
})->throws(ExpectationFailedException::class);
