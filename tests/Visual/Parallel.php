<?php

use Symfony\Component\Process\Process;

$run = function (): ?string {
    $process = new Process(
        array_merge(['php', '-d', 'memory_limit=512M', 'bin/pest', '--parallel', '--processes=3', '--passthru-php=-d memory_limit=512M'], func_get_args()),
        dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->setTimeout(300.0);

    $process->run();

    return removeAnsiEscapeSequences($process->getOutput());
};

test('parallel', function () use ($run): void {
    $output = $run('--exclude-group=integration');
    $output = implode("\n", array_slice(explode("\n", (string) $output), -10));
    $profileOutput = $run('tests/Fixtures/Suites/SuccessOnly.php', '--profile');

    $expected = '2 deprecated, 4 warnings, 5 incomplete, 3 notices, 40 todos, 45 skipped, 2231 passed (4542 assertions)';

    expect($output)
        ->toContain("Tests:    {$expected}")
        ->and(
            str_contains($output, 'Parallel: 3 processes')
            && str_contains((string) $profileOutput, 'Top 10 slowest tests:')
            && str_contains((string) $profileOutput, 'can pass with comparison')
            && str_contains((string) $profileOutput, 'can also pass'),
        )->toBeTrue();
})->skipOnWindows();

test('a parallel test can extend another test with same name', function () use ($run): void {
    expect($run('tests/Fixtures/Inheritance'))->toContain('Tests:    1 skipped, 1 passed (1 assertions)');
})->skipOnWindows();

test('parallel reports invalid datasets as failures', function () use ($run): void {
    expect($run('tests/Fixtures/Suites/ParallelInvalidDataset'))
        ->toContain("A dataset named [missing.dataset] does not exist. You may create one using `dataset('missing.dataset', ['a', 'b']);`.")
        ->toContain('Tests:    1 failed, 1 passed (1 assertions)')
        ->toContain('Parallel: 3 processes');
})->skipOnWindows();

test('parallel prints the full name of a failed test with -v', function (): void {
    $failedLine = function (string ...$options): string {
        $process = new Process(
            ['php', 'bin/pest', '--parallel', '--processes=2', 'tests/Fixtures/Suites/ParallelLongName.php', ...$options],
            dirname(__DIR__, 2),
            ['COLUMNS' => '80', 'COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
        );

        $process->run();

        preg_match('/^.*FAILED.*$/m', (string) removeAnsiEscapeSequences($process->getOutput()), $matches);

        return $matches[0] ?? '';
    };

    expect($failedLine())
        ->toContain('ParallelLongName')
        ->not->toContain('a data set name at the end')
        ->and($failedLine('-v'))
        ->toContain('a data set name at the end');
})->skipOnWindows();

test('parallel prints the testdox report', function () use ($run): void {
    expect($run('tests/Fixtures/Suites/ParallelTestDox.php', '--testdox', '--colors=never'))
        ->toContain('✔ it passes <info>')
        ->toContain('✘ it fails')
        ->toContain("-    'key' => 'expected',")
        ->not->toContain('TestResultCollection');
})->skipOnWindows();

test('parallel writes the testdox logs', function (string $option, string $expected) use ($run): void {
    $file = sys_get_temp_dir().'/pest-parallel-testdox-'.bin2hex(random_bytes(8));

    $run('tests/Fixtures/Suites/ParallelTestDox.php', $option.'='.$file);

    expect($file)->toBeFile()
        ->and(file_get_contents($file))->toContain($expected);

    unlink($file);
})->with([
    'text' => ['--testdox-text', ' [x] it passes <info>'],
    'html' => ['--testdox-html', '<li class="success">it passes &lt;info&gt;</li>'],
])->skipOnWindows();

test('parallel lets extensions register event subscribers', function (): void {
    $process = new Process(
        ['php', 'bin/pest', '--configuration', 'tests/Fixtures/Suites/ParallelExtensionSubscriber.xml', '--parallel', '--processes=2'],
        dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    expect($process->getExitCode())->toBe(0)
        ->and(removeAnsiEscapeSequences($process->getOutput()))
        ->not->toContain('failed')
        ->toContain('Parallel: 2 processes');
})->skipOnWindows();

test('sets Laravel parallel flags', function (array $options, array $databaseFlags): void {
    $process = new Process(
        [PHP_BINARY, '-d', 'auto_prepend_file=', 'tests/Fixtures/Suites/ParallelLaravelFlags.php', '--parallel', ...$options],
        dirname(__DIR__, 2),
        [
            'LARAVEL_PARALLEL_TESTING' => false,
            'LARAVEL_PARALLEL_TESTING_RECREATE_DATABASES' => false,
            'LARAVEL_PARALLEL_TESTING_DROP_DATABASES' => false,
        ],
    );

    $process->mustRun();

    $expectedFlags = ['LARAVEL_PARALLEL_TESTING', ...$databaseFlags];

    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'server' => $expectedFlags,
        'env' => $expectedFlags,
    ]);
})->with([
    'without database options' => [[], []],
    'recreate databases' => [['--recreate-databases'], ['LARAVEL_PARALLEL_TESTING_RECREATE_DATABASES']],
    'drop databases' => [['--drop-databases'], ['LARAVEL_PARALLEL_TESTING_DROP_DATABASES']],
]);

test('parallel can have multiple exclude-groups', function () use ($run): void {
    $singleExclude = $run('--exclude-group=integration');
    $doubleExclude = $run('--exclude-group=integration', '--exclude-group=container');

    preg_match('/(\d+) passed/', (string) $singleExclude, $singleMatch);
    preg_match('/(\d+) passed/', (string) $doubleExclude, $doubleMatch);

    expect((int) $doubleMatch[1])->toBeLessThan((int) $singleMatch[1])
        ->and($doubleExclude)->toContain('Parallel: 3 processes');
})->skipOnWindows();

test('parallel can have multiple groups', function () use ($run): void {
    $output = $run('tests/Fixtures/Suites/MultipleGroups', '--group=one', '--group=two');

    expect($output)
        ->toContain('Tests:    2 passed (2 assertions)')
        ->toContain('Parallel: 3 processes');
})->skipOnWindows();

test('parallel accepts the options that the workers ignore', function (string $option) use ($run): void {
    expect($run('tests/Fixtures/Inheritance', $option))
        ->toContain('Tests:    1 skipped, 1 passed (1 assertions)')
        ->toContain('Parallel: 3 processes');
})->with([
    '--no-results',
    '--do-not-cache-result',
    '--do-not-record-test-run-history',
])->skipOnWindows();

test('parallel records the test run history', function () use ($run): void {
    $cacheDirectory = sys_get_temp_dir().'/pest-parallel-history-'.bin2hex(random_bytes(8));

    $run('tests/Fixtures/Inheritance', '--cache-directory='.$cacheDirectory);

    expect($cacheDirectory.'/test-run-history')->toBeFile();

    unlink($cacheDirectory.'/test-run-history');
    rmdir($cacheDirectory);
})->skipOnWindows();

test('parallel does not record the test run history when asked not to', function (string $option) use ($run): void {
    $cacheDirectory = sys_get_temp_dir().'/pest-parallel-history-'.bin2hex(random_bytes(8));

    expect($run('tests/Fixtures/Inheritance', '--cache-directory='.$cacheDirectory, $option))
        ->toContain('Tests:    1 skipped, 1 passed (1 assertions)')
        ->and($cacheDirectory.'/test-run-history')->not->toBeFile();

    rmdir($cacheDirectory);
})->with([
    '--do-not-cache-result',
    '--do-not-record-test-run-history',
])->skipOnWindows();

test('parallel group-filtered run is not considered empty when a worker ends on a fully filtered file', function (): void {
    $process = new Process(
        ['php', 'bin/pest', '--parallel', '--processes=1', '--group=filtered', 'tests/Fixtures/Suites/ParallelGroupFilteredLastFile'],
        dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    expect(removeAnsiEscapeSequences($process->getOutput()))->toContain('Tests:    1 passed (1 assertions)')
        ->and($process->getExitCode())->toBe(0);
})->skipOnWindows();

test('parallel group-filtered run still fails when the selection matches no tests', function (): void {
    $process = new Process(
        ['php', 'bin/pest', '--parallel', '--processes=3', '--group=missing', 'tests/Fixtures/Suites/ParallelGroupFilteredLastFile'],
        dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    expect(removeAnsiEscapeSequences($process->getOutput()))->toContain('No tests found.')
        ->and($process->getExitCode())->toBe(1);
})->skipOnWindows();

test('parallel accepts a path after the option separator', function () use ($run): void {
    expect($run('--', 'tests/Fixtures/ExampleTest.php'))
        ->toContain('Tests:    1 passed (1 assertions)')
        ->toContain('Parallel: 3 processes');
})->skipOnWindows();

test('parallel sends the test files to the workers in the configured order', function (array $arguments, array $expected): void {
    $process = new Process(
        ['php', 'bin/pest', '--parallel', '--processes=1', '--verbose', 'tests/Fixtures/Suites/ParallelOrder', ...$arguments],
        dirname(__DIR__, 2),
        ['COLLISION_PRINTER' => 'DefaultPrinter', 'COLLISION_IGNORE_DURATION' => 'true', 'PAO_DISABLE' => '1'],
    );

    $process->run();

    preg_match_all('/executing: .*?(\w+)\.php/', removeAnsiEscapeSequences($process->getOutput()), $matches);

    expect($matches[1])->toBe($expected);
})->with([
    'no order' => [[], ['PhpUnitTest', 'FirstTest', 'SecondTest']],
    'reverse order' => [['--order-by=reverse'], ['SecondTest', 'PhpUnitTest', 'FirstTest']],
])->skipOnWindows();
