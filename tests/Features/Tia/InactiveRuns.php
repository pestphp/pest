<?php

declare(strict_types=1);

use Pest\Plugins\Tia;
use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

test('does not update an existing TIA graph when TIA is off', function (array $arguments, bool $stopEarly): void {
    $project = Project::make('master');

    if ($stopEarly) {
        $path = 'tests/Feature/CoversCalculatorTest.php';
        $source = (string) file_get_contents($project->path($path));
        $project->write($path, str_replace('function (): void {', 'function (): void { expect(false)->toBeTrue();', $source));
        $project->git()->commit('make the first test fail');
    }

    $project->seed('master');
    $graph = $project->graphDir().DIRECTORY_SEPARATOR.Tia::KEY_GRAPH;
    $before = file_get_contents($graph);
    $result = $project->pest(...$arguments);

    expect($result->exitCode)->toBe($stopEarly ? 1 : 0, $result->describe())
        ->and(file_get_contents($graph))->toBe($before);
})->with([
    'full' => [[], false],
    'filtered' => [['--filter=adds two numbers'], false],
    'path-filtered' => [['tests/Unit/CalculatorTest.php'], false],
    'explicit no-tia' => [['--no-tia'], false],
    'early stop' => [['--stop-on-failure'], true],
])->skipOnWindows();
