<?php

use Pest\Plugins\Concerns\HandleArguments;

test('pushArgument inserts before the option separator when the keys have gaps', function (): void {
    $argumentHandler = new class
    {
        use HandleArguments;
    };

    $arguments = [0 => 'bin/pest', 2 => '--', 3 => 'tests/Fixtures/ExampleTest.php'];

    expect($argumentHandler->pushArgument('--no-output', $arguments))
        ->toBe(['bin/pest', '--no-output', '--', 'tests/Fixtures/ExampleTest.php']);
});
