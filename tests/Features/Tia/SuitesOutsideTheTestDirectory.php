<?php

declare(strict_types=1);

use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

function tiaProjectWithModuleSuite(): Project
{
    $project = Project::make('master', overlay: 'module-suites');
    $project->seed('master');

    $project->mutateGraph(function (array $graph): array {
        $graph['edges']['modules/billing/tests/Unit/InvoiceTest.php'] = [];

        return $graph;
    });

    return $project;
}

test('a default watch pattern selects the tests of every suite', function (array $arguments): void {
    $project = tiaProjectWithModuleSuite();

    $project->write('.env.testing', 'APP_ENV=testing');

    $result = $project->pest('--tia', '--filtered', ...$arguments);

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->affected())->toBe(Project::TOTAL_TESTS + 1, $result->describe());
})->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows();

test('a fixture selects the tests of its own suite', function (array $arguments): void {
    $project = tiaProjectWithModuleSuite();

    $project->write('modules/billing/tests/Fixtures/invoice.json', '{}');

    $result = $project->pest('--tia', '--filtered', ...$arguments);

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->affected())->toBe(1, $result->describe());
})->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows();
