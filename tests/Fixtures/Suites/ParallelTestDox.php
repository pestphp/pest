<?php

it('passes <info>')->assertTrue(true);

it('fails', function () {
    expect(['key' => 'actual'])->toBe(['key' => 'expected']);
});
