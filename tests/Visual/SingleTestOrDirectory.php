<?php

use Symfony\Component\Process\Process;

$run = function (string $target, $decorated = false): ?string {
    $process = new Process(['php', 'bin/pest', $target, '--colors=always'], dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    return $decorated ? $process->getOutput() : removeAnsiEscapeSequences($process->getOutput());
};

$snapshot = function ($name): string|false {
    $testsPath = dirname(__DIR__);

    return file_get_contents(implode(DIRECTORY_SEPARATOR, [
        $testsPath,
        '.snapshots',
        "$name.txt",
    ]));
};

test('allows to run a single test', function () use ($run, $snapshot): void {
    expect($run('tests/Fixtures/DirectoryWithTests/ExampleTest.php'))->toContain($snapshot('allows-to-run-a-single-test'));
})->skipOnWindows();

test('allows to run a directory', function () use ($run, $snapshot): void {
    expect($run('tests/Fixtures/DirectoryWithTests'))->toContain($snapshot('allows-to-run-a-directory'));
})->skipOnWindows();

test('allows to run a single test using its namespace', function () use ($run, $snapshot): void {
    expect($run('Tests\\Fixtures\\DirectoryWithTests\\ExampleTest'))->toContain($snapshot('allows-to-run-a-single-test'));
})->skipOnWindows();

test('keeps namespace filters unchanged', function () use ($snapshot): void {
    $process = new Process([
        'php',
        'bin/pest',
        'tests/Fixtures/DirectoryWithTests',
        '--filter',
        'Tests\\\\Fixtures\\\\DirectoryWithTests\\\\ExampleTest',
        '--colors=never',
    ], dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    expect(removeAnsiEscapeSequences($process->getOutput()))->toContain($snapshot('allows-to-run-a-single-test'));
})->skipOnWindows();

test('matches a filter anchored after the trailing space of a description', function (): void {
    $process = new Process([
        'php',
        'bin/pest',
        'tests/Fixtures/Suites/TrailingSpaceDescription.php',
        '--filter',
        '/^(P\\\\)?Tests\\\\Fixtures\\\\Suites\\\\TrailingSpaceDescription::has\\sa\\strailing\\sspace\\s$/',
        '--colors=never',
    ], dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    expect($process->getExitCode())->toBe(0)
        ->and(removeAnsiEscapeSequences($process->getOutput()))->toContain('Tests:    1 passed (1 assertions)');
})->skipOnWindows();

test('converts a namespace after the retry flag', function () use ($snapshot): void {
    $process = new Process([
        'php',
        'bin/pest',
        '--retry',
        'Tests\\Fixtures\\DirectoryWithTests\\ExampleTest',
        '--colors=never',
    ], dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    expect($process->getExitCode())->toBe(0)
        ->and(removeAnsiEscapeSequences($process->getOutput()))->toContain($snapshot('allows-to-run-a-single-test'));
})->skipOnWindows();

it('disable decorating printer when colors is set to never', function () use ($snapshot): void {
    $process = new Process([
        'php',
        './bin/pest',
        '--colors=never',
        'tests/Fixtures/DirectoryWithTests/ExampleTest.php',
    ], dirname(__DIR__, 2), ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1']);
    $process->run();
    $output = $process->getOutput();
    expect($output)->toContain($snapshot('disable-decorating-printer'));
})->skipOnWindows();

test('allows to run a single test after the option separator', function (): void {
    $process = new Process(
        ['php', 'bin/pest', '--', 'tests/Fixtures/ExampleTest.php'],
        dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    expect(removeAnsiEscapeSequences($process->getOutput()))->toContain('Tests:    1 passed (1 assertions)');
})->skipOnWindows();
