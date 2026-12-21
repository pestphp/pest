<?php

use Pest\Arch\Exceptions\ArchExpectationFailedException;
use Tests\Fixtures\Arch\ToHavePublicMethodsBesides\StaticMethods;
use Tests\Fixtures\Arch\ToHavePublicMethodsBesides\UserController;

test('pass', function (): void {
    expect(UserController::class)->not->toHaveProtectedMethodsBesides(['protectedMethod']);
});

test('failures', function (): void {
    expect(UserController::class)->not->toHaveProtectedMethods();
})->throws(ArchExpectationFailedException::class);

test('failures point at the line of a static method', function (): void {
    try {
        expect(StaticMethods::class)->not->toHaveProtectedMethods();
    } catch (ArchExpectationFailedException $exception) {
        expect($exception->toCollisionEditor()->getLine())->toBe(14);

        return;
    }

    $this->fail('The class passed the expectation.');
});
