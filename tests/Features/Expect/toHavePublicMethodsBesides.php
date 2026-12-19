<?php

use Pest\Arch\Exceptions\ArchExpectationFailedException;
use Tests\Fixtures\Arch\ToHavePublicMethodsBesides\StaticMethods;
use Tests\Fixtures\Arch\ToHavePublicMethodsBesides\UserController;

test('pass', function (): void {
    expect(UserController::class)->not->toHavePublicMethodsBesides(['publicMethod']);
});

test('failures', function (): void {
    expect(UserController::class)->not->toHavePublicMethods();
})->throws(ArchExpectationFailedException::class);

test('failures point at the line of a static method', function (): void {
    try {
        expect(StaticMethods::class)->not->toHavePublicMethods();
    } catch (ArchExpectationFailedException $exception) {
        expect($exception->toCollisionEditor()->getLine())->toBe(9);

        return;
    }

    $this->fail('The class passed the expectation.');
});
