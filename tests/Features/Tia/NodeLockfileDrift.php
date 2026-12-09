<?php

declare(strict_types=1);

use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

function tiaSeedWithNodeLockfile(Project $project): void
{
    $project->write('yarn.lock', "vite@^7.0.0:\n  version \"7.0.0\"\n");
    $project->git()->commit('add a Node lockfile');

    $project->seed('master');

    $project->mutateGraph(function (array $graph): array {
        $graph['test_inertia_components'] = ['tests/Unit/GreeterTest.php' => ['Dashboard']];

        return $graph;
    });
}

test('a Node lockfile change keeps the graph and re-runs only JS-dependent tests', function (array $arguments): void {
    $project = Project::make('master');
    tiaSeedWithNodeLockfile($project);

    $storedLock = $project->graph()['fingerprint']['structural']['package_lock'];

    $project->write('yarn.lock', "vite@^7.0.0:\n  version \"7.0.1\"\n");
    $project->git()->commit('bump vite');

    $result = $project->pest('--tia', ...$arguments);

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->output)->not->toContain('fresh graph')
        ->and($result->output)->toContain('1 affected test file (from the Node lockfile change)')
        ->and($result->affected())->toBe(2, $result->describe())
        ->and($result->replayed())->toBe(4, $result->describe())
        ->and($project->graph()['fingerprint']['structural']['package_lock'])->not->toBe($storedLock);

    $result = $project->pest('--tia', ...$arguments);

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->output)->not->toContain('Node lockfile')
        ->and($result->affected())->toBe(0, $result->describe())
        ->and($result->replayed())->toBe(6, $result->describe());
})->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows();

test('a Node lockfile change keeps its re-runs until a run completes', function (): void {
    $project = Project::make('master');
    $test = 'tests/Unit/GreeterTest.php';
    $project->write($test, str_replace(
        "test('greets a person', function (): void {",
        "test('greets a person', function (): void {\n    expect(dirname(__DIR__, 2).'/halt')->not->toBeFile();",
        file_get_contents($project->path($test)),
    ));
    $project->git()->commit('let the greeter test be halted');

    tiaSeedWithNodeLockfile($project);

    $storedLock = $project->graph()['fingerprint']['structural']['package_lock'];

    $project->write('yarn.lock', "vite@^7.0.0:\n  version \"7.0.1\"\n");
    $project->git()->commit('bump vite');
    $project->write('halt', '');

    $result = $project->pest('--tia', '--bail');

    expect($result->exitCode)->toBe(1, $result->describe())
        ->and($project->graph()['fingerprint']['structural']['package_lock'])->toBe($storedLock);

    unlink($project->path('halt'));

    $result = $project->pest('--tia');

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->affected())->toBe(2, $result->describe())
        ->and($project->graph()['fingerprint']['structural']['package_lock'])->not->toBe($storedLock);
})->skipOnWindows();

test('a Node lockfile change alongside another structural change rebuilds the graph', function (): void {
    $project = Project::make('master');
    tiaSeedWithNodeLockfile($project);

    $project->write('yarn.lock', "vite@^7.0.0:\n  version \"7.0.1\"\n");
    $project->write('composer.lock', str_replace(
        '"content-hash": "0000000000000000000000000000000000"',
        '"content-hash": "1111111111111111111111111111111111"',
        file_get_contents($project->path('composer.lock')),
    ));
    $project->git()->commit('bump vite and composer');

    $result = $project->pest('--tia');

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->output)->toContain('fresh graph (composer.lock, Node lockfile changed)')
        ->and($result->replayed())->toBe(0, $result->describe())
        ->and($result->tally())->toContain(Project::TOTAL_TESTS.' passed');
})->skipOnWindows();

test('--fresh still rebuilds the graph after a Node lockfile change', function (): void {
    $project = Project::make('master');
    tiaSeedWithNodeLockfile($project);

    $project->write('yarn.lock', "vite@^7.0.0:\n  version \"7.0.1\"\n");
    $project->git()->commit('bump vite');

    $result = $project->pest('--tia', '--fresh');

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->output)->not->toContain('from the Node lockfile change')
        ->and($result->replayed())->toBe(0, $result->describe())
        ->and($result->tally())->toContain(Project::TOTAL_TESTS.' passed');
})->skipOnWindows();

test('a Node lockfile change rebuilds the graph when the default watch patterns are off', function (): void {
    $project = Project::make('master');
    $project->write('tests/Pest.php', file_get_contents($project->path('tests/Pest.php')).
        "\npest()->tia()->withoutDefaultWatchPatterns();\n");
    $project->git()->commit('disable default watch patterns');
    tiaSeedWithNodeLockfile($project);

    $project->write('yarn.lock', "vite@^7.0.0:\n  version \"7.0.1\"\n");
    $project->git()->commit('bump vite');

    $result = $project->pest('--tia');

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->output)->toContain('fresh graph (Node lockfile changed)')
        ->and($result->replayed())->toBe(0, $result->describe())
        ->and($result->tally())->toContain(Project::TOTAL_TESTS.' passed');
})->skipOnWindows();
