<?php

declare(strict_types=1);

it('accepts a dataset name', function (string $value) {
    expect($value)->toBeString();
})->with([
    "invalid \xC0\x80 bytes" => ['a'],
    "noncharacter \u{FFFE}" => ['b'],
]);
