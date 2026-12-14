<?php

declare(strict_types=1);

use Pest\Plugins\Tia;
use Pest\Plugins\Tia\BaselineSync;
use Pest\Plugins\Tia\CoverageCollector;
use Pest\Plugins\Tia\ExternalSources;
use Pest\Plugins\Tia\FileState;
use Pest\Plugins\Tia\Recorder;
use Pest\Plugins\Tia\WatchPatterns;
use Pest\Restarters\XdebugRestarter;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

function tiaReplayNeedsCoverage(Project $project, ?string $root = null, ?string $defaultBranch = null): bool
{
    $root ??= $project->path();
    $previousDirectory = getcwd();
    $previousEnvironment = $_ENV;
    $state = new FileState($project->stateDirFor($root));
    $output = new BufferedOutput;
    $watchPatterns = new WatchPatterns;

    if ($defaultBranch !== null) {
        $watchPatterns->setDefaultBranch($defaultBranch);
    }

    chdir($root);
    ExternalSources::flush();

    try {
        return new Tia($output, new Recorder, new CoverageCollector, $watchPatterns, $state, new BaselineSync($state, $output, $watchPatterns))
            ->replayNeedsCoverage($root, ['bin/pest', '--tia']);
    } finally {
        $_ENV = $previousEnvironment;
        ExternalSources::flush();

        if ($previousDirectory !== false) {
            chdir($previousDirectory);
        }
    }
}

/**
 * @param  array<string, string>  $globals
 * @param  array<int, string>  $phpunitArguments
 */
function tiaWorkerDroppable(array $globals, array $phpunitArguments = []): bool
{
    $previousServer = $_SERVER;
    $previousEnvironment = $_ENV;
    $previousTia = getenv('PEST_TIA');

    $_SERVER['PARATEST'] = '1';
    putenv('PEST_TIA');
    unset($_ENV['PEST_TIA'], $_SERVER['PEST_TIA']);

    foreach ($globals as $key => $value) {
        $_ENV['PEST_PARALLEL_GLOBAL_'.$key] = json_encode(['value' => $value], JSON_THROW_ON_ERROR);
    }

    try {
        $droppable = new ReflectionMethod(XdebugRestarter::class, 'runLooksDroppable')->invoke(
            new XdebugRestarter,
            ['bin/worker.php', '--status-file', '/tmp/status', '--phpunit-argv', serialize(['vendor/bin/phpunit', ...$phpunitArguments, '--no-coverage'])],
            sys_get_temp_dir(),
        );
    } finally {
        $_SERVER = $previousServer;
        $_ENV = $previousEnvironment;
        putenv($previousTia === false ? 'PEST_TIA' : 'PEST_TIA='.$previousTia);
    }

    assert(is_bool($droppable));

    return $droppable;
}

function tiaChangeCalculator(Project $project, string $directory = ''): void
{
    $path = ($directory === '' ? '' : $directory.'/').'app/Calculator.php';

    $project->write($path, str_replace(
        'return $a + $b;',
        'return $b + $a;',
        (string) file_get_contents($project->path($path)),
    ));
}

test('a replay with no php source change needs no coverage driver', function (): void {
    $project = Project::make('master');
    $project->seed('master');

    expect(tiaReplayNeedsCoverage($project))->toBeFalse();
})->skipOnWindows();

test('a replay with a change to a test file only needs no coverage driver', function (): void {
    $project = Project::make('master');
    $project->seed('master');

    $project->write('tests/Unit/CalculatorTest.php', str_replace(
        'adds two numbers',
        'adds two whole numbers',
        (string) file_get_contents($project->path('tests/Unit/CalculatorTest.php')),
    ));

    expect(tiaReplayNeedsCoverage($project))->toBeFalse();
})->skipOnWindows();

test('a replay with an uncommitted php source change needs a coverage driver', function (): void {
    $project = Project::make('master');
    $project->seed('master');

    tiaChangeCalculator($project);

    expect(tiaReplayNeedsCoverage($project))->toBeTrue();
})->skipOnWindows();

test('a replay with a committed php source change needs a coverage driver', function (): void {
    $project = Project::make('master');
    $project->seed('master');

    tiaChangeCalculator($project);
    $project->git()->commit('change the calculator');

    expect(tiaReplayNeedsCoverage($project))->toBeTrue();
})->skipOnWindows();

test('a replay reads the baseline of the configured default branch, as the run does', function (): void {
    $project = Project::make('master');
    $project->seed('develop');

    $project->git()->switchTo('feature-x', new: true);
    tiaChangeCalculator($project);
    $project->git()->commit('change the calculator');

    expect(tiaReplayNeedsCoverage($project, defaultBranch: 'develop'))->toBeTrue();
})->skipOnWindows();

test('a replay with a committed php change outside the project root needs a coverage driver', function (): void {
    $project = Project::make('master');
    $nested = $project->nested();
    $project->write('packages/shared/Shared.php', "<?php\n\n\$shared = 1;\n");
    $project->git()->commit('add the nested project and a shared package');
    $project->seedFor($nested, 'master');

    $project->write('packages/shared/Shared.php', "<?php\n\n\$shared = 2;\n");
    $project->git()->commit('change the shared package');

    expect(tiaReplayNeedsCoverage($project, $nested))->toBeTrue();
})->skipOnWindows();

test('a worker keeps xdebug when the parent does not replay', function (): void {
    expect(tiaWorkerDroppable([]))->toBeFalse();
});

test('a worker drops xdebug when the parent replays without recording edges', function (): void {
    expect(tiaWorkerDroppable(['TIA_REPLAYING' => '1'], ['--filter', 'Calculator']))->toBeTrue();
});

test('a worker keeps xdebug when the parent records edges during the replay', function (): void {
    expect(tiaWorkerDroppable(['TIA_REPLAYING' => '1', 'TIA_RECORDING' => '1']))->toBeFalse();
});

test('a worker keeps xdebug when it writes a coverage report', function (): void {
    expect(tiaWorkerDroppable(['TIA_REPLAYING' => '1'], ['--coverage-php', '/tmp/coverage.php']))->toBeFalse();
});

test('a worker drops xdebug when it only receives a coverage filter', function (): void {
    expect(tiaWorkerDroppable(['TIA_REPLAYING' => '1'], ['--coverage-filter', 'app']))->toBeTrue();
});
