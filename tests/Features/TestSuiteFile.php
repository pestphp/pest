<?php

use Symfony\Component\Process\Process;

it('runs a test suite file given by a path that is not canonical', function (): void {
    $process = new Process(
        ['php', 'bin/pest', '--configuration', 'tests/Fixtures/Suites/NonCanonicalFile.xml'],
        dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    $output = removeAnsiEscapeSequences($process->getOutput().$process->getErrorOutput());

    expect($process->getExitCode())->toBe(0, $output)
        ->and($output)->toContain('Tests:    4 passed');
});
