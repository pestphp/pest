<?php

declare(strict_types=1);

use Pest\Plugins\Tia;
use Pest\Support\Coverage;
use Tests\Fixtures\Tia\Project;

afterEach(function (): void {
    Project::destroyAll();
});

function coverageProject(): Project
{
    $project = Project::make('master');

    $project->write('support/helpers.php', <<<'PHP'
    <?php

    function salutation(): string
    {
        return 'visitor';
    }
    PHP);

    $project->write('support/Limit.php', <<<'PHP'
    <?php

    final class Limit
    {
        public const int MAX = 1;

        public function never(): int
        {
            return 0;
        }
    }
    PHP);

    $project->write('routes/web.php', <<<'PHP'
    <?php

    return ['/' => 'home'];
    PHP);

    $project->write('tests/Unit/OutsideSourceTest.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use Fixture\App\Greeter;

    require_once dirname(__DIR__, 2).'/support/helpers.php';

    test('uses files outside the coverage source', function (): void {
        $routes = require dirname(__DIR__, 2).'/routes/web.php';
        require_once dirname(__DIR__, 2).'/support/Limit.php';

        expect((new Greeter)->greet(salutation()))->toBe('Hello, visitor!')
            ->and($routes)->toHaveCount(Limit::MAX);
    });

    test('collects no coverage', function (): void {
        expect((new Fixture\App\Calculator)->add(1, 1))->toBe(2);
    })->coversNothing();

    test('is skipped once it ran', function (): void {
        (new Fixture\App\Calculator)->subtract(1, 1);

        $this->markTestSkipped();
    });
    PHP);

    $project->git()->commit('add a test that uses files outside the coverage source');

    return $project;
}

/**
 * @return array<string, array<int, string>>
 */
function recordedEdges(Project $project): array
{
    $graph = $project->graph() ?? ['edges' => [], 'files' => []];

    $edges = array_map(function (array $ids) use ($graph): array {
        $files = array_map(fn (int $id): string => $graph['files'][$id], $ids);
        sort($files);

        return $files;
    }, $graph['edges']);

    ksort($edges);

    return $edges;
}

function coberturaReport(Project $project): string
{
    return (string) preg_replace(
        '/timestamp="\d+"/',
        '',
        str_replace($project->path, '', (string) file_get_contents($project->path('.home/cobertura.xml'))),
    );
}

test('a coverage report records the same dependency graph as a plain run', function (array $arguments): void {
    $plain = coverageProject();
    $plain->pest('--tia', '--fresh');

    $project = coverageProject();
    $recording = $project->pest('--tia', '--fresh', ...$arguments);

    expect($recording->exitCode)->toBe(0, $recording->describe())
        ->and(recordedEdges($project))->toBe(recordedEdges($plain))
        ->and(recordedEdges($project)['tests/Unit/OutsideSourceTest.php'] ?? [])
        ->toBe(['app/Calculator.php', 'app/Greeter.php', 'routes/web.php', 'support/Limit.php', 'support/helpers.php', 'tests/Unit/OutsideSourceTest.php']);

    $project->write('support/helpers.php', <<<'PHP'
    <?php

    function salutation(): string
    {
        return 'stranger';
    }
    PHP);

    $replay = $project->pest('--tia');

    expect($replay->exitCode)->toBe(1, $replay->describe())
        ->and($replay->affected())->toBe(3, $replay->describe())
        ->and($replay->replayed())->toBe(Project::TOTAL_TESTS, $replay->describe());
})->with([
    'pest coverage' => [['--coverage']],
    'phpunit coverage report' => [['--coverage-text']],
    'parallel pest coverage' => [['--coverage', '--parallel', '--processes=2']],
    'parallel phpunit coverage report' => [['--coverage-cobertura=.home/cobertura.xml', '--parallel', '--processes=2']],
])->skipOnWindows()->skip(! Project::canRecordWithCoverage(), 'Coverage runs cannot record');

test('recording a dependency graph leaves the coverage report alone', function (array $arguments): void {
    $environment = ['PEST_TIA' => '1'];

    $reference = coverageProject();
    $expected = $reference->pestWithEnvironment($reference->path, $environment, '--no-tia', '--coverage-cobertura=.home/cobertura.xml', ...$arguments);

    $project = coverageProject();
    $recording = $project->pestWithEnvironment($project->path, $environment, '--fresh', '--coverage-cobertura=.home/cobertura.xml', ...$arguments);

    expect($expected->exitCode)->toBe(0, $expected->describe())
        ->and($recording->exitCode)->toBe(0, $recording->describe())
        ->and($reference->graphExists())->toBeFalse()
        ->and($project->graphExists())->toBeTrue()
        ->and(coberturaReport($project))->toContain('Calculator.php')->not->toContain('helpers.php')
        ->and(coberturaReport($project))->toBe(coberturaReport($reference));
})->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows()->skip(! Project::canRecordWithCoverage(), 'Coverage runs cannot record');

test('a coverage report records the edges of a test that stops before it is prepared', function (array $arguments): void {
    $project = Project::make('master');

    $project->write('tests/Unit/ClosedTest.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    beforeEach(function (): void {
        (new Fixture\App\Calculator)->add(1, 1);

        $this->markTestSkipped();
    });

    test('is skipped before it ran', function (): void {
        expect(true)->toBeTrue();
    });
    PHP);
    $project->git()->commit('add a test that stops before it is prepared');

    $result = $project->pest('--tia', '--fresh', '--coverage', ...$arguments);

    expect($result->exitCode)->toBe(0, $result->describe())
        ->and(recordedEdges($project)['tests/Unit/ClosedTest.php'] ?? [])->toBe(['app/Calculator.php', 'tests/Unit/ClosedTest.php'])
        ->and(recordedEdges($project)['tests/Unit/GreeterTest.php'] ?? [])->toBe(['app/Greeter.php', 'tests/Unit/GreeterTest.php']);
})->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows()->skip(! Project::canRecordWithCoverage(), 'Coverage runs cannot record');

test('path and branch coverage do not found a dependency graph', function (string $granularity): void {
    $project = Project::make('master');

    $result = $project->pest('--tia', '--coverage-text', $granularity);

    expect($project->graphExists())->toBeFalse()
        ->and($result->output)->toContain('narrows the edges');
})->with(['--path-coverage', '--branch-coverage'])->skipOnWindows();

test('a coverage report does not found a dependency graph', function (array $arguments): void {
    $project = Project::make('master');

    $project->pest('--tia', ...$arguments);

    expect($project->graphExists())->toBeFalse();
})->with([
    'pest coverage' => [['--coverage']],
    'phpunit coverage report' => [['--coverage-text']],
    'parallel' => [['--coverage', '--parallel', '--processes=2']],
])->skipOnWindows()->skip(Project::canRecordWithCoverage(), 'Coverage runs record');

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
        ->and($result->output)->toContain(Project::canRecordWithCoverage() ? 'fresh graph (composer.lock changed)' : 'narrows the edges');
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
        ->and($edges)->toContain('app/Greeter.php')
        ->and($edges)->toContain('app/Calculator.php');
})->with(Project::SEQUENTIAL_AND_PARALLEL)->skipOnWindows()->skip(! Coverage::isAvailable(), 'Coverage is not available');
