<?php

test('fails with a description long enough to be cut off by a narrow terminal', function (string $value): void {
    expect($value)->toBe('expected');
})->with(['a data set name at the end' => ['actual']]);
