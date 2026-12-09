<?php

declare(strict_types=1);

use Pest\Plugins\Tia;
use Pest\Support\Coverage;
use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

test('enforces the coverage threshold after replacing a foreign cache', function (): void {
    $projectWithHalfCoverage = static function (): Project {
        $project = Project::make('master');
        $configuration = file_get_contents($project->path('phpunit.xml'));
        $project->write('phpunit.xml', str_replace(
            '<directory suffix=".php">./app</directory>',
            '<file>./app/CoverageProbe.php</file>',
            $configuration,
        ));
        $project->write('app/CoverageProbe.php', <<<'SOURCE'
        <?php

        namespace Fixture\App;

        final class CoverageProbe
        {
            public static function covered(): int
            {
                return 1;
            }

            public static function uncovered(): int
            {
                return 2;
            }
        }
        SOURCE);
        $testPath = 'tests/Unit/CalculatorTest.php';
        $project->write($testPath, str_replace(
            "expect((new Calculator)->add(1, 2))->toBe(3);",
            "expect((new Calculator)->add(1, 2))->toBe(3);\n    require_once __DIR__.'/../../app/CoverageProbe.php';\n    expect(\\Fixture\\App\\CoverageProbe::covered())->toBe(1);",
            file_get_contents($project->path($testPath)),
        ));
        $project->git()->commit('add half-covered source fixture');
        $project->seed('master');

        return $project;
    };

    $producer = $projectWithHalfCoverage();
    $run = $producer->pest('--tia', '--coverage');
    $cache = $producer->graphDir().DIRECTORY_SEPARATOR.Tia::KEY_COVERAGE_CACHE;

    if ($run->exitCode !== 0 || !is_file($cache)) {
        throw new RuntimeException($run->describe());
    }

    $coverage = unserialize(gzdecode(file_get_contents($cache)));
    $data = $coverage->getData(true);
    foreach ($data->coveredFiles() as $file) {
        $relative = str_starts_with($file, $producer->path().DIRECTORY_SEPARATOR)
            ? substr($file, strlen($producer->path()) + 1)
            : $file;
        $data->renameFile($file, $producer->path($relative));
    }
    $foreign = gzencode(serialize($coverage));
    Project::destroyAll();

    $consumer = $projectWithHalfCoverage();
    file_put_contents($consumer->graphDir().DIRECTORY_SEPARATOR.Tia::KEY_COVERAGE_CACHE, $foreign);
    $fallback = $consumer->pest('--tia', '--coverage', '--min=90');
    $replay = $consumer->pest('--tia', '--coverage', '--min=90');

    expect($fallback->exitCode)->toBe(1, $fallback->describe())
        ->and($fallback->output)->toContain('Total: 50.0 %')
        ->and($fallback->replayed())->toBe(0)
        ->and($replay->exitCode)->toBe(1, $replay->describe())
        ->and($replay->output)->toContain('Total: 50.0 %')
        ->and($replay->replayed())->toBe(Project::TOTAL_TESTS);
})->skipOnWindows()->skip(! Coverage::isAvailable(), 'Coverage is not available');
