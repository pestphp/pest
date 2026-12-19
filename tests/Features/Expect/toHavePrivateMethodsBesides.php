<?php

use Pest\Arch\Exceptions\ArchExpectationFailedException;
use Tests\Fixtures\Arch\ToHavePublicMethodsBesides\StaticMethods;
use Tests\Fixtures\Arch\ToHavePublicMethodsBesides\UserController;

test('pass', function (): void {
    expect(UserController::class)->not->toHavePrivateMethodsBesides(['privateMethod']);
});

test('failures', function (): void {
    expect(UserController::class)->not->toHavePrivateMethods();
})->throws(ArchExpectationFailedException::class);

test('failures point at the line of a static method', function (): void {
    try {
        expect(StaticMethods::class)->not->toHavePrivateMethods();
    } catch (ArchExpectationFailedException $exception) {
        expect($exception->toCollisionEditor()->getLine())->toBe(19);

        return;
    }

    $this->fail('The class passed the expectation.');
});
