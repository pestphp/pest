<?php

use Pest\Plugins\Tia;
use Pest\Plugins\Tia\ChangedFiles;
use Pest\Plugins\Tia\ConfigurationFile;
use Pest\Plugins\Tia\FileState;
use Pest\Plugins\Tia\Fingerprint;
use Pest\Plugins\Tia\Graph;
use Pest\Plugins\Tia\Storage;
use Pest\Support\Str;
use Symfony\Component\Process\Process;

it('does not write a TIA graph on a plain run', function (): void {
    $projectRoot = dirname(__DIR__, 2);
    $home = sys_get_temp_dir().'/pest-tia-plain-'.bin2hex(random_bytes(8));

    mkdir($home, 0755, true);

    try {
        $process = new Process(
            [PHP_BINARY, 'bin/pest', '--colors=never', 'tests/Fixtures/Suites/SuccessOnly.php'],
            $projectRoot,
            [
                'COLLISION_PRINTER' => 'DefaultPrinter',
                'COLLISION_IGNORE_DURATION' => 'true',
                'PARATEST' => 0,
                'PAO_DISABLE' => '1',
                'HOME' => $home,
            ],
        );

        $process->run();

        expect($process->getExitCode())->toBe(0);

        $written = [];

        if (is_dir($home)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS)) as $path) {
                if ($path->getFilename() === Tia::KEY_GRAPH) {
                    $written[] = $path->getPathname();
                }
            }
        }

        expect($written)->toBeEmpty();
    } finally {
        $paths = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($paths as $path) {
            $path->isDir() ? @rmdir($path->getPathname()) : @unlink($path->getPathname());
        }

        @rmdir($home);
    }
})->skipOnWindows();

it('does not run user hooks when replaying cached skipped and incomplete results', function (): void {
    $projectRoot = dirname(__DIR__, 2);
    $home = sys_get_temp_dir().'/pest-tia-'.bin2hex(random_bytes(8));
    $fixture = 'tests/Fixtures/Suites/TiaReplayHooks.php';
    $configuration = 'tests/Fixtures/Suites/TiaReplayHooks.xml';

    mkdir($home, 0755, true);

    try {
        $changedFiles = new ChangedFiles($projectRoot);
        $branch = $changedFiles->currentBranch() ?? 'main';
        $sha = $changedFiles->currentSha();

        $id = fn (string $description): string => 'P\Tests\Fixtures\Suites\TiaReplayHooks::'.Str::evaluable($description);

        $graph = new Graph($projectRoot);
        $graph->setFingerprint(Fingerprint::compute($projectRoot, ConfigurationFile::at($projectRoot.DIRECTORY_SEPARATOR.$configuration)));
        $graph->setRecordedAtSha($branch, $sha);
        $graph->setLastRunTree($branch, $changedFiles->snapshotTree($changedFiles->since($sha) ?? []));
        $graph->markKnownTestFiles([$fixture]);
        $graph->setResult($branch, $id('replayed pass'), 0, '', 0.01, 1, $fixture);
        $graph->setResult($branch, $id('replayed skip'), 1, 'cached skip', 0.01, 0, $fixture);
        $graph->setResult($branch, $id('replayed incomplete'), 2, 'cached incomplete', 0.01, 0, $fixture);

        $originalHome = getenv('HOME');
        putenv('HOME='.$home);

        try {
            $storage = new FileState(Storage::tempDir($projectRoot));
        } finally {
            putenv($originalHome === false ? 'HOME' : 'HOME='.$originalHome);
        }

        expect($storage->write(Tia::KEY_GRAPH, $graph->encode()))->toBeTrue();

        $process = new Process(
            ['php', 'bin/pest', '--configuration', $configuration, '--tia'],
            $projectRoot,
            [
                'COLLISION_PRINTER' => 'DefaultPrinter',
                'COLLISION_IGNORE_DURATION' => 'true',
                'PARATEST' => 0,
                'PAO_DISABLE' => '1',
                'HOME' => $home,
                'CI_DEFAULT_BRANCH' => $branch,
            ],
        );

        $process->run();

        $output = removeAnsiEscapeSequences($process->getOutput().$process->getErrorOutput());

        expect($output)->toContain('3 replayed')
            ->and($output)->not->toContain('must not run for replayed tests')
            ->and($output)->toContain('1 incomplete, 1 skipped, 1 passed')
            ->and($process->getExitCode())->toBe(0);
    } finally {
        $paths = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($paths as $path) {
            $path->isDir() ? @rmdir($path->getPathname()) : @unlink($path->getPathname());
        }

        @rmdir($home);
    }
})->skipOnWindows();
