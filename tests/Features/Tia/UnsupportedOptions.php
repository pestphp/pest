<?php

declare(strict_types=1);

use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

test('a seed option cannot be combined with tia', function (string $option): void {
    $project = Project::make();

    $result = $project->pest('--tia', $option, '123');

    expect($result->exitCode)->toBe(1, $result->describe())
        ->and($result->output)->toContain(sprintf('The [%s] option cannot be combined with [--tia].', $option));
})->with(['--random-order-seed', '--random-seed'])->skipOnWindows();
