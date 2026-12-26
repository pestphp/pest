<?php

declare(strict_types=1);

use Pest\Plugins\Tia;
use Pest\Support\Coverage;
use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

test('a coverage report does not found a dependency graph', function (array $arguments): void {
    $project = Project::make('master');

    $project->pest('--tia', ...$arguments);

    expect($project->graphExists())->toBeFalse();
})->with([
    'pest coverage' => [['--coverage']],
    'phpunit coverage report' => [['--coverage-text']],
    'parallel' => [['--coverage', '--parallel', '--processes=2']],
])->skipOnWindows();

test('a plain run after a coverage run records the whole project scope', function (): void {
    $project = Project::make('master');

    $project->pest('--tia', '--coverage');
    $project->pest('--tia');

    $graph = $project->graph();

    if ($graph === null) {
        expect($project->graphExists())->toBeFalse();

        return;
    }

    expect(array_keys($graph['edges']))->toEqualCanonicalizing(array_keys(Project::EDGES))
        ->and($graph['files'])->toContain('tests/Unit/CalculatorTest.php')
        ->and($graph['files'])->toContain('app/Calculator.php');
})->skipOnWindows();

test('xml-configured coverage does not prevent tia recording', function (): void {
    $project = Project::make('master');

    $project->write('phpunit.xml', <<<'XML_WRAP'
    <?xml version="1.0" encoding="UTF-8"?>
    <phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
             xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/10.0/phpunit.xsd"
             bootstrap="vendor/autoload.php"
             cacheDirectory=".phpunit.cache"
             colors="true"
             failOnRisky="true"
             failOnWarning="false"
    >
      <testsuites>
        <testsuite name="default">
          <directory suffix="Test.php">./tests</directory>
        </testsuite>
      </testsuites>
      <coverage>
        <report>
          <clover outputFile="coverage/clover.xml" />
        </report>
      </coverage>
      <source>
        <include>
          <directory suffix=".php">./app</directory>
        </include>
      </source>
    </phpunit>
    XML_WRAP);

    $result = $project->pest('--tia');

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($project->graphExists())->toBeTrue()
        ->and(array_keys($project->graph()['edges']))->toEqualCanonicalizing(array_keys(Project::EDGES));
})->skipOnWindows()->skip(! Coverage::isAvailable(), 'Coverage is not available');

test('a coverage report leaves the edges of an existing graph alone', function (): void {
    $project = Project::make('master');
    $project->seed('master');

    $project->pest('--tia', '--coverage');
    $delta = $project->delta();

    expect($delta->edgesMoved())->toBeFalse($delta->summary())
        ->and($delta->filesMoved())->toBeFalse($delta->summary())
        ->and($delta->removed())->toBe(0, $delta->summary())
        ->and($delta->added())->toBe(0, $delta->summary());
})->skipOnWindows();

test('a coverage run keeps the coverage cache when the fingerprint matches', function (): void {
    $project = Project::make('master');
    $project->seed('master');

    $cache = $project->graphDir().DIRECTORY_SEPARATOR.'coverage.bin.gz';
    file_put_contents($cache, 'stale-coverage');

    $result = $project->pest('--tia', '--coverage-text');

    expect($cache)->toBeFile($result->describe())
        ->and(file_get_contents($cache))->toBe('stale-coverage');
})->skipOnWindows();

test('a coverage run drops the coverage cache when composer.lock drifts', function (): void {
    $project = Project::make('master');
    $project->seed('master');

    $cache = $project->graphDir().DIRECTORY_SEPARATOR.'coverage.bin.gz';
    file_put_contents($cache, 'stale-coverage');

    $project->write('composer.lock', (string) json_encode([
        'content-hash' => 'drifted-lock',
        'packages' => [],
        'packages-dev' => [],
    ]));

    $result = $project->pest('--tia', '--coverage-text');

    expect($cache)->not->toBeFile($result->describe())
        ->and($project->graphExists())->toBeTrue($result->describe())
        ->and($result->output)->toContain('narrows the edges');
})->skipOnWindows();

test('a coverage cache that cannot be merged runs the full suite with coverage and rebuilds it', function (Closure $cache): void {
    $project = Project::make('master');
    $project->seed('master');

    file_put_contents($project->graphDir().DIRECTORY_SEPARATOR.Tia::KEY_COVERAGE_CACHE, $cache());

    $fallback = $project->pest('--tia', '--coverage');
    $replay = $project->pest('--tia', '--coverage');

    expect($fallback->exitCode)->toBe(0, $fallback->describe())
        ->and($fallback->replayed())->toBe(0, $fallback->describe())
        ->and($fallback->tally())->toContain(Project::TOTAL_TESTS.' passed')
        ->and($fallback->output)->toContain('Total: 100.0 %')
        ->and($replay->replayed())->toBe(Project::TOTAL_TESTS, $replay->describe())
        ->and($replay->output)->toContain('Total: 100.0 %');
})->with([
    'unreadable' => fn (): string => 'stale-coverage',
    'recorded in another checkout' => function (): string {
        $checkout = Project::make('master');
        $checkout->seed('master');
        $checkout->pest('--tia', '--coverage');

        $coverage = unserialize((string) gzdecode((string) file_get_contents($checkout->graphDir().DIRECTORY_SEPARATOR.Tia::KEY_COVERAGE_CACHE)));
        $data = $coverage->getData(true);

        foreach ($data->coveredFiles() as $file) {
            $data->renameFile($file, $checkout->path($file));
        }

        return (string) gzencode(serialize($coverage));
    },
])->skipOnWindows()->skip(! Coverage::isAvailable(), 'Coverage is not available');

test('a coverage report adds a new dependency to the edges of an existing graph', function (array $arguments): void {
    $project = Project::make('master');
    $project->seed('master');

    $project->write('app/Greeter.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace Fixture\App;

    final class Greeter
    {
        public function greet(string $name): string
        {
            (new Calculator)->add(1, 1);

            return sprintf('Hello, %s!', $name);
        }
    }
    PHP);

    $result = $project->pest('--tia', '--coverage', ...$arguments);

    $graph = $project->graph();
    $edges = array_map(fn (int $id): string => $graph['files'][$id], $graph['edges']['tests/Unit/GreeterTest.php']);

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and($graph['baselines']['master']['tree'])->toHaveKey('app/Greeter.php')
        ->and($edges)->toContain('app/Greeter.php')
        ->and($edges)->toContain('app/Calculator.php');
})->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows()->skip(! Coverage::isAvailable(), 'Coverage is not available');
