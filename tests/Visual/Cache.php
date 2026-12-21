<?php

declare(strict_types=1);

use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

test('runs when the cache directory of pest cannot be used', function (array $arguments): void {
    $project = Project::withoutGit();
    $project->write('phpunit.xml', str_replace(
        'cacheDirectory=".phpunit.cache"',
        '',
        (string) file_get_contents($project->path('phpunit.xml')),
    ));
    $project->write('vendor/pestphp/pest/.temp', '');

    $result = $project->pest(...$arguments);

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->tally())->toContain('6 passed')
        ->and($project->path('.phpunit.result.cache'))->not->toBeFile();
})->with(Project::SEQUENTIAL_AND_PARALLEL);

test('parallel run passes when the test run history cannot be written', function (): void {
    $project = Project::withoutGit();
    mkdir($project->path('.phpunit.cache/test-run-history/.phpunit.result.cache'), 0755, true);

    $result = $project->pest('--parallel', '--processes=2');

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->tally())->toContain('6 passed');
});
