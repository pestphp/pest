<?php

declare(strict_types=1);

use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

test('a run on changed code keeps the result a replay of the recorded code reads', function (array $refresh, array $arguments): void {
    $project = Project::make('master');

    $fixed = (string) file_get_contents($project->path('app/Calculator.php'));
    $broken = str_replace('return $a + $b;', 'return $a - $b;', $fixed);

    $project->write('app/Calculator.php', $broken);
    $project->git()->commit('break add');
    $project->seed('master', failing: ['adds two numbers', 'adds within a feature test']);

    $project->write('app/Calculator.php', $fixed);
    $project->pest(...$refresh);
    $project->write('app/Calculator.php', $broken);

    $result = $project->pest('--tia', ...$arguments);

    expect($result->exitCode)->toBe(1, $result->describe())
        ->and($result->tally())->toContain('2 failed');
})->with([
    'a partial run' => [['--no-tia', 'tests/Unit/CalculatorTest.php']],
    'a scoped run' => [['--tia', 'tests/Unit/CalculatorTest.php']],
    'a full run' => [['--no-tia']],
])->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows();

test('a run on changed code refreshes the results the change does not reach', function (array $refresh): void {
    $project = Project::make('master');
    $project->seed('master');

    $project->write('app/Calculator.php', str_replace(
        'return $a + $b;',
        'return $b + $a;',
        (string) file_get_contents($project->path('app/Calculator.php')),
    ));

    $project->snapshot();
    $project->pest(...$refresh);
    $delta = $project->delta();

    expect($delta->writtenCount())->toBe(2, $delta->summary())
        ->and($delta->isResultsOnly())->toBeTrue($delta->summary());
})->with([
    'a partial run' => [['--no-tia', 'tests/Unit']],
    'a full run' => [['--no-tia']],
])->skipOnWindows();
