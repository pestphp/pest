<?php

use Pest\Arch\Exceptions\ArchExpectationFailedException;
use Tests\Fixtures\Arch\ToUseFloat\ClassesOnOneLine;
use Tests\Fixtures\Arch\ToUseFloat\FloatAfterSuppressed;
use Tests\Fixtures\Arch\ToUseFloat\FloatAlias;
use Tests\Fixtures\Arch\ToUseFloat\FloatCast;
use Tests\Fixtures\Arch\ToUseFloat\FloatConversion;
use Tests\Fixtures\Arch\ToUseFloat\FloatDnfType;
use Tests\Fixtures\Arch\ToUseFloat\FloatInClassAttribute;
use Tests\Fixtures\Arch\ToUseFloat\FloatInFirstClass;
use Tests\Fixtures\Arch\ToUseFloat\FloatInSecondClass;
use Tests\Fixtures\Arch\ToUseFloat\FloatInSwitch;
use Tests\Fixtures\Arch\ToUseFloat\FloatLiteral;
use Tests\Fixtures\Arch\ToUseFloat\FloatProperty;
use Tests\Fixtures\Arch\ToUseFloat\FloatReturnType;
use Tests\Fixtures\Arch\ToUseFloat\FloatSuppressed;
use Tests\Fixtures\Arch\ToUseFloat\OwnConversion\WithOwnConversion;
use Tests\Fixtures\Arch\ToUseFloat\WithImportedConversion;
use Tests\Fixtures\Arch\ToUseFloat\WithoutFloat;

dataset('classes that use float', [
    'property type' => [FloatProperty::class, 9],
    'return type' => [FloatReturnType::class, 9],
    'literal' => [FloatLiteral::class, 11],
    'cast' => [FloatCast::class, 11],
    'conversion function' => [FloatConversion::class, 11],
    'conversion function in a switch case' => [FloatInSwitch::class, 12],
    'imported alias of a conversion function' => [FloatAlias::class, 13],
    'use after a suppressed use' => [FloatAfterSuppressed::class, 16],
    'union with an intersection group' => [FloatDnfType::class, 12],
    'first of two classes in one file' => [FloatInFirstClass::class, 11],
    'attribute of the class' => [FloatInClassAttribute::class, 7],
]);

test('a class without float passes', function (): void {
    expect(WithoutFloat::class)->not->toUseFloat();
});

test('a class that uses float fails on the line of the first use', function (string $class, int $line): void {
    try {
        expect($class)->not->toUseFloat();
    } catch (ArchExpectationFailedException $exception) {
        expect($exception->getMessage())->toEndWith('not to use float.')
            ->and($exception->toCollisionEditor()->getLine())->toBe($line);

        return;
    }

    $this->fail('The class passed the expectation.');
})->with('classes that use float');

test('a class passes when only a later class of its file uses float', function (): void {
    expect(FloatInSecondClass::class)->not->toUseFloat();
});

test('a class fails the positive expectation when only a later class of its file uses float')
    ->throws(ArchExpectationFailedException::class, 'to use float.')
    ->expect(FloatInSecondClass::class)
    ->toUseFloat();

test('a class passes when only a later class on its line uses float', function (): void {
    expect(ClassesOnOneLine::class)->not->toUseFloat();
});

test('a class fails the positive expectation when only a later class on its line uses float')
    ->throws(ArchExpectationFailedException::class, 'to use float.')
    ->expect(ClassesOnOneLine::class)
    ->toUseFloat();

test('a class that calls a function of its own namespace with a conversion name passes', function (string $class): void {
    expect($class)->not->toUseFloat();
})->with([
    'declared in the namespace' => [WithOwnConversion::class],
    'imported from a namespace' => [WithImportedConversion::class],
]);

test('a class with only suppressed uses passes', function (): void {
    expect(FloatSuppressed::class)->not->toUseFloat();
});

test('a namespace without float passes', function (): void {
    expect('Tests\Fixtures\Arch\ToUseFloat')
        ->not->toUseFloat()
        ->ignoring([
            FloatProperty::class,
            FloatReturnType::class,
            FloatLiteral::class,
            FloatCast::class,
            FloatConversion::class,
            FloatInSwitch::class,
            FloatAlias::class,
            FloatAfterSuppressed::class,
            FloatDnfType::class,
            FloatInFirstClass::class,
            FloatInClassAttribute::class,
        ]);
});

test('a class that uses float passes the positive expectation', function (string $class): void {
    expect($class)->toUseFloat();
})->with('classes that use float');

test('a class without float fails the positive expectation')
    ->throws(ArchExpectationFailedException::class, 'to use float.')
    ->expect(WithoutFloat::class)
    ->toUseFloat();
