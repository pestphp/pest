<?php

declare(strict_types=1);

namespace Tests\Fixtures\Tia;

use FilesystemIterator;
use Pest\Plugins\Tia;
use Pest\Plugins\Tia\ByteSafeJson;
use Pest\Plugins\Tia\ChangedFiles;
use Pest\Plugins\Tia\ConfigurationFile;
use Pest\Plugins\Tia\ExternalSources;
use Pest\Plugins\Tia\FileState;
use Pest\Plugins\Tia\Fingerprint;
use Pest\Plugins\Tia\Graph;
use Pest\Plugins\Tia\Storage;
use Pest\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * @internal
 */
final class Project
{
    /**
     * @var array<string, array<int, string>>
     */
    public const array EDGES = [
        'tests/Unit/CalculatorTest.php' => ['app/Calculator.php'],
        'tests/Unit/GreeterTest.php' => ['app/Greeter.php'],
        'tests/Feature/CoversCalculatorTest.php' => ['app/Calculator.php'],
    ];

    /**
     * @var array<string, array<int, string>>
     */
    public const array TESTS = [
        'tests/Unit/CalculatorTest.php' => ['adds two numbers', 'subtracts two numbers'],
        'tests/Unit/GreeterTest.php' => ['greets a person', 'greets the world'],
        'tests/Feature/CoversCalculatorTest.php' => ['adds within a feature test', 'subtracts within a feature test'],
    ];

    public const int TOTAL_TESTS = 6;

    /**
     * @var array<string, array<int, array<int, string>>>
     */
    public const array SEQUENTIAL_AND_PARALLEL = [
        'sequential' => [[]],
        'parallel' => [['--parallel', '--processes=2']],
    ];

    /**
     * @var array<int, self>
     */
    private static array $created = [];

    private ?GitRepo $repo = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $snapshot = null;

    /**
     * @var array<int, string>
     */
    private array $extraPaths = [];

    private string $graphRoot;

    private function __construct(public readonly string $path)
    {
        $this->graphRoot = $path;
    }

    public static function make(string $branch = 'master', ?string $overlay = null): self
    {
        $project = self::scaffold($overlay);

        $project->git()->init($branch);
        $project->git()->addOrigin();
        $project->git()->setOriginHead($branch);

        return $project;
    }

    public static function destroyAll(): void
    {
        while (self::$created !== []) {
            array_pop(self::$created)->destroy();
        }
    }

    public static function withoutGit(?string $overlay = null): self
    {
        return self::scaffold($overlay);
    }

    public function git(): GitRepo
    {
        return $this->repo ??= new GitRepo($this->path);
    }

    public function path(string $relative = ''): string
    {
        return $relative === '' ? $this->path : $this->path.DIRECTORY_SEPARATOR.$relative;
    }

    public function write(string $relative, string $contents): void
    {
        $path = $this->path($relative);
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create [%s].', $directory));
        }

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException(sprintf('Unable to write [%s].', $path));
        }
    }

    public function nested(string $directory = 'nested'): string
    {
        $path = $this->path($directory);

        if (! is_dir($path) && ! @mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new RuntimeException(sprintf('Unable to create [%s].', $path));
        }

        self::copy(__DIR__.'/app', $path);

        $this->write($directory.DIRECTORY_SEPARATOR.'.gitignore', implode("\n", ['/vendor/', '/.phpunit.cache/', '']));

        $this->scaffoldVendor($path);

        return $path;
    }

    public function worktree(string $branch): string
    {
        $path = $this->path.'-worktree-'.preg_replace('/[^a-z0-9]+/i', '-', $branch);

        $this->git()->worktree($path, $branch);
        $this->scaffoldVendor($path);
        $this->extraPaths[] = $path;

        return $path;
    }

    public function pest(string ...$arguments): PestResult
    {
        return $this->pestIn($this->path, ...$arguments);
    }

    public function pestIn(string $directory, string ...$arguments): PestResult
    {
        return $this->pestWithEnvironment($directory, [], ...$arguments);
    }

    public function pestFrom(string $directory, string $workingDirectory, string ...$arguments): PestResult
    {
        return $this->run($directory, $workingDirectory, [], array_values($arguments));
    }

    public static function canRecordWithCoverage(): bool
    {
        return extension_loaded('xdebug')
            && ! filter_var((string) ini_get('pcov.enabled'), FILTER_VALIDATE_BOOL);
    }

    /**
     * @param  array<string, string|false>  $environment
     */
    public function pestWithEnvironment(string $directory, array $environment, string ...$arguments): PestResult
    {
        return $this->run($directory, $directory, $environment, array_values($arguments));
    }

    /**
     * @param  array<string, string|false>  $environment
     * @param  array<int, string>  $arguments
     */
    private function run(string $directory, string $workingDirectory, array $environment, array $arguments): PestResult
    {
        $process = new Process(
            [PHP_BINARY, $directory.'/vendor/pestphp/pest/bin/pest', ...$arguments],
            $workingDirectory,
            [
                ...GitRepo::ENV,
                'COLLISION_PRINTER' => 'DefaultPrinter',
                'COLLISION_IGNORE_DURATION' => 'true',
                'PARATEST' => '0',
                'PAO_DISABLE' => '1',
                'XDEBUG_MODE' => 'coverage',
                'HOME' => $this->home(),
                'CI' => false,
                'GITHUB_EVENT_PATH' => false,
                'CI_DEFAULT_BRANCH' => false,
                'CI_COMMIT_BRANCH' => false,
                'GITHUB_ACTIONS' => false,
                'GITHUB_REF_NAME' => false,
                'GITLAB_CI' => false,
                'CIRCLECI' => false,
                'COMPOSER' => false,
                ...$environment,
            ],
        );

        $process->setTimeout(180.0);
        $process->run();

        return new PestResult(
            $arguments,
            $process->getOutput().$process->getErrorOutput(),
            (int) $process->getExitCode(),
        );
    }

    /**
     * @param  array<int, string>  $failing
     */
    public function seed(string $branch, bool $sentinel = true, array $failing = [], ?string $configuration = null): void
    {
        $this->seedFor($this->path, $branch, $sentinel, $failing, $configuration === null ? [] : ['--configuration', $configuration]);
    }

    /**
     * @param  array<int, string>  $failing
     * @param  array<int, string>  $arguments
     */
    public function seedFor(string $root, string $branch, bool $sentinel = true, array $failing = [], array $arguments = []): void
    {
        $this->graphRoot = $root;

        ExternalSources::flush();

        $previous = getcwd();

        if ($previous !== false) {
            chdir($root);
        }

        try {
            $this->seedGraphFor($root, $branch, $sentinel, $failing, $arguments);
        } finally {
            if ($previous !== false) {
                chdir($previous);
            }
        }
    }

    /**
     * @param  array<int, string>  $failing
     * @param  array<int, string>  $arguments
     */
    private function seedGraphFor(string $root, string $branch, bool $sentinel, array $failing, array $arguments): void
    {
        putenv('COMPOSER');

        $changedFiles = new ChangedFiles($root);
        $sha = new GitRepo($root)->sha();

        $graph = new Graph($root);
        $graph->setFingerprint(Fingerprint::compute($root, ConfigurationFile::fromArguments($arguments), $arguments));
        $graph->setRecordedAtSha($branch, $sha);

        $graph->setLastRunTree($branch, $changedFiles->baselineTree($sha, ExternalSources::ignoredInputs($root, $arguments)));

        $graph->markKnownTestFiles(array_keys(self::EDGES));

        foreach (self::EDGES as $testFile => $sourceFiles) {
            $graph->link($testFile, $testFile);

            foreach ($sourceFiles as $sourceFile) {
                $graph->link($testFile, $sourceFile);
            }
        }

        foreach (self::TESTS as $testFile => $descriptions) {
            foreach ($descriptions as $description) {
                $failed = in_array($description, $failing, true);

                $graph->setResult(
                    $branch,
                    self::testId($testFile, $description),
                    $failed ? 7 : 0,
                    $failed ? 'cached failure' : '',
                    0.05,
                    1,
                    $testFile,
                );
            }
        }

        if (! $this->state()->write(Tia::KEY_GRAPH, $graph->encode())) {
            throw new RuntimeException('Unable to persist the seeded graph.');
        }

        $sentinel ? $this->sentinel() : $this->snapshot();
    }

    public function detachGraph(): string
    {
        $json = $this->state()->read(Tia::KEY_GRAPH);

        if ($json === null) {
            throw new RuntimeException('There is no graph to detach.');
        }

        if (! $this->state()->delete(Tia::KEY_GRAPH)) {
            throw new RuntimeException('Unable to remove the detached graph.');
        }

        $this->snapshot();

        return $json;
    }

    /**
     * @return array<string, string>
     */
    public function gh(string $mode = 'ok', string $payload = '{}'): array
    {
        self::mirror(__DIR__.'/stubs/gh', $this->path('stub/gh'));
        chmod($this->path('stub/gh'), 0755);

        $this->write('payload/graph.json', $payload);

        return [
            'PATH' => $this->path('stub').PATH_SEPARATOR.getenv('PATH'),
            'GH_STUB_MODE' => $mode,
            'GH_STUB_PAYLOAD' => $this->path('payload/graph.json'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function glab(string $mode = 'ok', string $payload = '{}', string $host = 'gitlab.com'): array
    {
        $this->git()->setOriginUrl(sprintf('git@%s:pestphp/tia-fixture.git', $host));

        self::mirror(__DIR__.'/stubs/glab', $this->path('stub/glab'));
        chmod($this->path('stub/glab'), 0755);

        $this->write('payload/graph.json', $payload);

        return [
            'PATH' => $this->path('stub').PATH_SEPARATOR.getenv('PATH'),
            'GLAB_STUB_MODE' => $mode,
            'GLAB_STUB_PAYLOAD' => $this->path('payload/graph.json'),
        ];
    }

    public static function testId(string $testFile, string $description): string
    {
        $basename = basename($testFile, '.php');
        $dotPosition = strpos($basename, '.');

        if ($dotPosition !== false) {
            $basename = substr($basename, 0, $dotPosition);
        }

        $relative = dirname(ucfirst($testFile)).DIRECTORY_SEPARATOR.$basename;

        return 'P\\'.str_replace(DIRECTORY_SEPARATOR, '\\', $relative).'::'.Str::evaluable($description);
    }

    public function sentinel(): void
    {
        $this->mutateGraph(function (array $graph): array {
            foreach ($graph['baselines'] ?? [] as $branch => $baseline) {
                foreach (array_keys($baseline['results'] ?? []) as $testId) {
                    $graph['baselines'][$branch]['results'][$testId]['time'] = 9.999;

                    if ((int) ($baseline['results'][$testId]['assertions'] ?? 0) > 0) {
                        $graph['baselines'][$branch]['results'][$testId]['assertions'] = 42;
                    }
                }
            }

            return $graph;
        });
    }

    public function addBaseline(string $branch): void
    {
        $this->mutateGraph(function (array $graph) use ($branch): array {
            $graph['baselines'][$branch] = ['sha' => null, 'tree' => [], 'results' => []];

            return $graph;
        });
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $callback
     */
    public function mutateGraph(callable $callback): void
    {
        $graph = $this->graph();

        if ($graph === null) {
            throw new RuntimeException('There is no graph to mutate.');
        }

        $this->state()->write(Tia::KEY_GRAPH, ByteSafeJson::encode($callback($graph)));

        $this->snapshot();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function graph(): ?array
    {
        $json = $this->state()->read(Tia::KEY_GRAPH);

        if ($json === null) {
            return null;
        }

        $graph = ByteSafeJson::decode($json);

        return is_array($graph) ? $graph : null;
    }

    /**
     * @return array<int, string>
     */
    public function branchKeys(): array
    {
        $baselines = $this->graph()['baselines'] ?? [];

        return is_array($baselines) ? array_map(strval(...), array_keys($baselines)) : [];
    }

    public function graphDir(): string
    {
        return $this->stateDirFor($this->graphRoot);
    }

    public function stateDirFor(string $root): string
    {
        return $this->withHome(fn (): string => Storage::tempDir($root));
    }

    public function graphExists(): bool
    {
        return is_file($this->graphDir().DIRECTORY_SEPARATOR.Tia::KEY_GRAPH);
    }

    public function snapshot(): void
    {
        $this->snapshot = $this->graph();
    }

    public function delta(): GraphDelta
    {
        return new GraphDelta($this->snapshot, $this->graph());
    }

    public function scaffoldVendor(string $directory): void
    {
        $this->scaffoldPest($directory.'/vendor/pestphp/pest', $directory.'/vendor', '/pestphp/pest/src');
    }

    public function scaffoldCheckout(string $directory): void
    {
        $this->scaffoldPest($directory, $directory.'/vendor', '/../src');
    }

    public function destroy(): void
    {
        foreach ([...$this->extraPaths, $this->path] as $path) {
            $this->remove($path);
        }
    }

    private function home(): string
    {
        return $this->path.DIRECTORY_SEPARATOR.'.home';
    }

    private function state(): FileState
    {
        return new FileState($this->graphDir());
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withHome(callable $callback): mixed
    {
        $original = getenv('HOME');

        putenv('HOME='.$this->home());

        try {
            return $callback();
        } finally {
            putenv($original === false ? 'HOME' : 'HOME='.$original);
        }
    }

    private static function scaffold(?string $overlay): self
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-tia-'.bin2hex(random_bytes(8));

        if (! @mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new RuntimeException(sprintf('Unable to create [%s].', $path));
        }

        $real = realpath($path);

        $project = new self($real === false ? $path : $real);

        self::$created[] = $project;

        self::copy(__DIR__.'/app', $project->path);

        if ($overlay !== null) {
            self::copy(__DIR__.'/overlays/'.$overlay, $project->path);
        }

        $project->write('.gitignore', implode("\n", ['/vendor/', '/.home/', '/.phpunit.cache/', '']));

        $project->scaffoldVendor($project->path);
        @mkdir($project->home(), 0755, true);

        return $project;
    }

    private function scaffoldPest(string $pest, string $vendor, string $sourceFromVendor): void
    {
        $pestRoot = dirname(__DIR__, 3);

        foreach (['src', 'overrides', 'resources', 'stubs'] as $tree) {
            self::mirror($pestRoot.'/'.$tree, $pest.'/'.$tree);
        }

        foreach (['pest', 'worker.php'] as $binary) {
            self::mirror($pestRoot.'/bin/'.$binary, $pest.'/bin/'.$binary);
        }

        self::mirror($pestRoot.'/composer.json', $pest.'/composer.json');

        if (! is_dir($vendor.'/bin') && ! @mkdir($vendor.'/bin', 0755, true)) {
            throw new RuntimeException(sprintf('Unable to create [%s].', $vendor.'/bin'));
        }

        file_put_contents($vendor.'/autoload.php', sprintf(
            "<?php\n\n\$loader = require %s;\n\$loader->addPsr4('Pest\\\\', __DIR__.%s, true);\n\nreturn \$loader;\n",
            var_export($pestRoot.'/vendor/autoload.php', true),
            var_export($sourceFromVendor, true),
        ));

        self::mirror($pestRoot.'/vendor/pest-plugins.json', $vendor.'/pest-plugins.json');
    }

    private static function mirror(string $from, string $to): void
    {
        if (is_dir($from)) {
            foreach (self::contentsOf($from) as $path) {
                self::mirror($path->getPathname(), $to.DIRECTORY_SEPARATOR.substr($path->getPathname(), strlen($from) + 1));
            }

            return;
        }

        $directory = dirname($to);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create [%s].', $directory));
        }

        if ((self::shareDevice($from, $directory) && @link($from, $to)) || @copy($from, $to)) {
            return;
        }

        throw new RuntimeException(sprintf('Unable to mirror [%s] into [%s].', $from, $to));
    }

    private static function shareDevice(string $from, string $directory): bool
    {
        $source = @stat($from);
        $target = @stat($directory);

        return $source !== false && $target !== false && $source['dev'] === $target['dev'];
    }

    /**
     * @return iterable<\SplFileInfo>
     */
    private static function contentsOf(string $directory): iterable
    {
        $paths = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($paths as $path) {
            if (! $path->isDir()) {
                yield $path;
            }
        }
    }

    private static function copy(string $from, string $to): void
    {
        $paths = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($paths as $path) {
            $target = $to.DIRECTORY_SEPARATOR.substr($path->getPathname(), strlen($from) + 1);

            if ($path->isDir()) {
                if (! is_dir($target) && ! @mkdir($target, 0755, true) && ! is_dir($target)) {
                    throw new RuntimeException(sprintf('Unable to create [%s].', $target));
                }

                continue;
            }

            if (! is_dir(dirname($target)) && ! @mkdir(dirname($target), 0755, true) && ! is_dir(dirname($target))) {
                throw new RuntimeException(sprintf('Unable to create [%s].', dirname($target)));
            }

            if (! @copy($path->getPathname(), $target)) {
                throw new RuntimeException(sprintf('Unable to copy [%s].', $path->getPathname()));
            }
        }
    }

    private function remove(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $paths = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($paths as $entry) {
            $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }

        @rmdir($path);
    }
}
