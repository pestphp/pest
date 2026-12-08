<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;

test('pass', function (): void {
    expect('abc')->toBeCamelCase()
        ->and('abcDef')->toBeCamelCase()
        ->and('abc-def')->not->toBeCamelCase()->not->toBeCamelCase()
        ->and('AbcDef')->not->toBeCamelCase();
});

test('pass with digits', function (): void {
    expect('addressLine1')->toBeCamelCase()
        ->and('sha256Hash')->toBeCamelCase()
        ->and('1stLine')->not->toBeCamelCase()
        ->and('line_1')->not->toBeCamelCase();
});

test('failures', function (): void {
    expect('Abc')->toBeCamelCase();
})->throws(ExpectationFailedException::class);

test('failures with custom message', function (): void {
    expect('Abc')->toBeCamelCase('oh no!');
})->throws(ExpectationFailedException::class, 'oh no!');

test('not failures', function (): void {
    expect('abcDef')->not->toBeCamelCase();
})->throws(ExpectationFailedException::class);
