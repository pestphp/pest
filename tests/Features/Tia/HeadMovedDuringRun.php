<?php

declare(strict_types=1);

use Pest\Support\Coverage;
use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

test('a commit that lands during a run is not stamped as the recorded baseline', function (array $arguments): void {
    $project = Project::make('master');
    $project->seed('master');

    $project->write('tests/Unit/GreeterTest.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use Fixture\App\Greeter;

        test('greets a person', function (): void {
            $root = dirname(__DIR__, 2);
            $marker = $root.'/commit-during-run';

            if (is_file($marker)) {
                unlink($marker);

                $calculator = $root.'/app/Calculator.php';
                file_put_contents($calculator, str_replace('return $a + $b;', 'return $a + $b + 1000;', (string) file_get_contents($calculator)));

                exec('git -C '.escapeshellarg($root).' commit --quiet --all --message "break add() during the run"', result_code: $exitCode);

                expect($exitCode)->toBe(0);
            }

            expect((new Greeter)->greet('Nuno'))->toBe('Hello, Nuno!');
        });

        test('greets the world', function (): void {
            expect((new Greeter)->greet('world'))->toBe('Hello, world!');
        });
        PHP);
    $project->git()->commit('a greeter test that commits while the run is in flight');
    $project->write('commit-during-run', '');

    $during = $project->pest('--tia', ...$arguments);

    expect($during->exitCode)->toBe(0, $during->describe())
        ->and($project->path('commit-during-run'))->not->toBeFile()
        ->and($during->output)->toContain('HEAD moved during the run');

    $after = $project->pest('--tia', ...$arguments);

    expect($after->exitCode)->toBe(1, $after->describe())
        ->and($after->tally())->toContain('failed')
        ->and($after->replayed())->toBeLessThan(Project::TOTAL_TESTS, $after->describe());
})->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows();

test('a source edit made during a run is picked up on the next run', function (array $arguments, bool $advanceHead): void {
    $project = Project::make('master');
    $project->seed('master');

    if ($advanceHead) {
        $source = file_get_contents($project->path('app/Calculator.php'));
        $project->write('app/Calculator.php', str_replace('return $a + $b;', 'return $a - $b;', $source));
        $project->git()->commit('break addition');
        $project->write('app/Calculator.php', $source);
    }

    file_put_contents($project->path('tests/Unit/GreeterTest.php'), <<<'PHP'

        afterAll(function (): void {
            $calculator = dirname(__DIR__, 2).'/app/Calculator.php';
            file_put_contents($calculator, str_replace('return $a + $b;', 'return $a - $b;', file_get_contents($calculator)));
        });
        PHP, FILE_APPEND);

    $during = $project->pest('--tia', '--log-junit', 'artifacts/results.xml', ...$arguments);

    expect($during->exitCode)->toBe(0, $during->describe())
        ->and($project->path('artifacts/results.xml'))->toBeFile()
        ->and($project->graph()['baselines']['master']['tree'])->toHaveKey('tests/Unit/GreeterTest.php')
        ->and(file_get_contents($project->path('app/Calculator.php')))->toContain('return $a - $b;');

    $after = $project->pest('--tia', ...$arguments);

    expect($after->exitCode)->toBe(1, $after->describe())
        ->and($after->tally())->toContain('2 failed');
})->with(Project::SEQUENTIAL_AND_PARALLEL)->with([
    'at the recorded commit' => [false],
    'with a newer commit undone locally' => [true],
])->skipOnWindows();

test('a fresh graph records edits present at the start of the run', function (array $arguments): void {
    $project = Project::make('master');
    $project->write('pending.txt', 'before the run');

    $result = $project->pest('--tia', '--fresh', '--log-junit', 'artifacts/results.xml', ...$arguments);
    $baseline = $project->graph()['baselines']['master'];

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($project->path('artifacts/results.xml'))->toBeFile()
        ->and($baseline['sha'])->toBe($project->git()->sha())
        ->and($baseline['tree'])->toHaveKey('pending.txt')->not->toHaveKey('artifacts/results.xml');
})->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows()->skip(! Coverage::isAvailable(), 'Coverage is not available');
