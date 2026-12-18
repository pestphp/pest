<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Tests\Fixtures\Tia\GitRepo;
use Tests\Fixtures\Tia\Project;

/**
 * @return array<int, string>
 */
function tiaExternalFeaturePackages(?string $created = null): array
{
    static $packages = [];

    if ($created !== null) {
        $packages[] = $created;

        return $packages;
    }

    $all = $packages;
    $packages = [];

    return $all;
}

afterEach(function (): void {
    Project::destroyAll();

    foreach (tiaExternalFeaturePackages() as $package) {
        new Process(['rm', '-rf', $package])->run();
    }
});

/**
 * @return array{0: Project, 1: string, 2: GitRepo}
 */
function tiaProjectWithExternalRepository(): array
{
    $project = Project::make('master');
    $package = $project->path().'-package';

    mkdir($package.'/src', 0755, true);
    file_put_contents($package.'/src/Shared.php', "<?php\n\nreturn 1;\n");
    tiaExternalFeaturePackages($package);

    $repository = new GitRepo($package);
    $repository->init('master');

    $manifest = json_decode((string) file_get_contents($project->path('composer.json')), true);
    $manifest['repositories'] = [['type' => 'path', 'url' => '../'.basename($package)]];
    $manifest['autoload'] = ['psr-4' => ['Shared\\' => '../'.basename($package).'/src']];
    $project->write('composer.json', (string) json_encode($manifest, JSON_PRETTY_PRINT));
    $project->write('tests/Pest.php', file_get_contents($project->path('tests/Pest.php'))."\nrequire_once __DIR__.'/../../".basename($package)."/src/Shared.php';\n");
    $project->git()->commit('load the shared package from its own repository');
    $project->seedFor($project->path(), 'master');

    return [$project, $package, $repository];
}

test('a path repository in another git repository replays its baseline', function (): void {
    [$project] = tiaProjectWithExternalRepository();

    $result = $project->pest('--tia');

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->output)->not->toContain('whose changes git cannot report')
        ->and($result->output)->not->toContain('uncommitted change')
        ->and($result->replayed())->toBe(Project::TOTAL_TESTS, $result->describe())
        ->and($result->affected())->toBe(0, $result->describe());
})->skipOnWindows();

test('a commit in another git repository rebuilds the graph once', function (): void {
    [$project, $package, $repository] = tiaProjectWithExternalRepository();

    file_put_contents($package.'/src/Shared.php', "<?php\n\nreturn 2;\n");
    $repository->commit('change the shared package');

    $first = $project->pest('--tia');
    $second = $project->pest('--tia');

    expect($first->exitCode)->toBe(0, $first->describe())
        ->and($first->output)->toContain('fresh graph')
        ->and($first->replayed())->toBe(0, $first->describe())
        ->and($first->tally())->toContain(Project::TOTAL_TESTS.' passed')
        ->and($second->exitCode)->toBe(0, $second->describe())
        ->and($second->replayed())->toBe(Project::TOTAL_TESTS, $second->describe());
})->skipOnWindows();

test('an uncommitted change in another git repository records nothing', function (): void {
    [$project, $package] = tiaProjectWithExternalRepository();
    $project->snapshot();

    file_put_contents($package.'/src/Shared.php', "<?php\n\nreturn 2;\n");

    $dirty = $project->pest('--tia');
    $delta = $project->delta();

    expect($dirty->exitCode)->toBe(0, $dirty->describe())
        ->and($dirty->output)->toContain('uncommitted changes in 1 repository')
        ->and($dirty->output)->toContain('recording nothing')
        ->and($dirty->replayed())->toBe(0, $dirty->describe())
        ->and($dirty->tally())->toContain(Project::TOTAL_TESTS.' passed')
        ->and($delta->writtenCount())->toBe(0, $delta->summary())
        ->and($delta->baselineUntouched('master'))->toBeTrue($delta->summary());

    file_put_contents($package.'/src/Shared.php', "<?php\n\nreturn 1;\n");

    $clean = $project->pest('--tia');

    expect($clean->replayed())->toBe(Project::TOTAL_TESTS, $clean->describe());
})->skipOnWindows();
