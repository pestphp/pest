<?php

declare(strict_types=1);

use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

test('a filtered configuration alone does not announce tia on a partial run without --tia', function (): void {
    $project = Project::make('master');
    $project->write('tests/Pest.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        require_once __DIR__.'/../app/Calculator.php';
        require_once __DIR__.'/../app/Greeter.php';

        pest()->tia()->filtered();
        PHP);
    $project->git()->commit('filter tia runs');

    $result = $project->pest('--no-tia', 'tests/Unit');

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($result->tally())->toContain('4 passed')
        ->and($result->output)->not->toContain('TIA does not apply to partial runs');
})->skipOnWindows();
