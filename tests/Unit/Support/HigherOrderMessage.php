<?php

use Pest\Support\HigherOrderMessage;
use PHPUnit\Framework\TestCase;

test('undefined method exceptions', function (): void {
    $message = new HigherOrderMessage(
        __FILE__,
        1,
        'foqwdqwd',
        []
    );

    expect(fn () => $message->call($this))->toThrow(function (ReflectionException $exception): void {
        expect($exception)
            ->getMessage()->toBe('Call to undefined method '.TestCase::class.'::foqwdqwd()')
            ->getLine()->toBe(1)
            ->getFile()->toBe(__FILE__);
    });
});
