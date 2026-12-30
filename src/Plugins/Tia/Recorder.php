<?php

declare(strict_types=1);

namespace Pest\Plugins\Tia;

use Closure;
use Pest\Support\Arr;
use Pest\Support\Container;
use Pest\TestSuite;
use PHPUnit\Runner\CodeCoverage as PhpUnitCodeCoverage;
use ReflectionClass;

/**
 * @internal
 */
final class Recorder
{
    private const array DATABASE_TRAITS = [
        'Illuminate\\Foundation\\Testing\\DatabaseMigrations',
        'Illuminate\\Foundation\\Testing\\DatabaseTransactions',
        'Illuminate\\Foundation\\Testing\\DatabaseTruncation',
        'Illuminate\\Foundation\\Testing\\RefreshDatabase',
    ];

    private ?string $currentTestFile = null;

    /** @var array<string, array<string, true>> */
    private array $perTestFiles = [];

    /** @var array<string, array<string, true>> */
    private array $perTestTables = [];

    /** @var array<string, array<string, true>> */
    private array $perTestInertiaComponents = [];

    /** @var array<string, true> */
    private array $perTestUsesDatabase = [];

    /** @var array<string, string|null> */
    private array $classFileCache = [];

    /** @var array<string, bool> */
    private array $classUsesDatabaseCache = [];

    private bool $active = false;

    private bool $captureCoverage = false;

    private bool $driverChecked = false;

    private bool $driverAvailable = false;

    private string $driver = 'none';

    private ?SourceScope $sourceScope = null;

    private bool $coverageFilterApplied = false;

    private ?ConfigurationFile $configuration = null;

    private bool $recordingWithCoverage = false;

    private bool $driverStarted = false;

    /** @var (Closure(string): bool)|null */
    private ?Closure $recordsTestFile = null;

    public function activate(?ConfigurationFile $configuration = null): void
    {
        $this->active = true;
        $this->captureCoverage = true;
        $this->configuration = $configuration;

        if ($configuration instanceof ConfigurationFile) {
            $this->restrictCoverageToSourceScope($configuration);
        }
    }

    public function activateLinkTracking(): void
    {
        $this->active = true;
    }

    /**
     * @param  Closure(string): bool  $recordsTestFile
     */
    public function recordOnly(Closure $recordsTestFile): void
    {
        $this->recordsTestFile = $recordsTestFile;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function driverAvailable(): bool
    {
        if (! $this->driverChecked) {
            if (function_exists('pcov\\start') && filter_var((string) ini_get('pcov.enabled'), FILTER_VALIDATE_BOOL)) {
                $this->driver = 'pcov';
                $this->driverAvailable = true;
            } elseif (function_exists('xdebug_start_code_coverage') && function_exists('xdebug_info')) {
                $modes = \xdebug_info('mode');

                if (is_array($modes) && in_array('coverage', $modes, true)) {
                    $this->driver = 'xdebug';
                    $this->driverAvailable = true;
                }
            }

            $this->driverChecked = true;
        }

        return $this->driverAvailable;
    }

    public function canRecordWithCoverage(): bool
    {
        return $this->driverAvailable() && $this->driver === 'xdebug';
    }

    public function recordWithCoverage(): void
    {
        if (! $this->captureCoverage || ! $this->configuration instanceof ConfigurationFile || ! $this->canRecordWithCoverage()) {
            return;
        }

        $coverage = PhpUnitCodeCoverage::instance();

        if (! $coverage->isActive() || $coverage->collectsBranchCoverage()) {
            return;
        }

        \xdebug_set_filter(\XDEBUG_FILTER_CODE_COVERAGE, \XDEBUG_FILTER_NONE, []);
        $this->coverageFilterApplied = false;
        $this->restrictCoverageToSourceScope($this->configuration);

        $this->recordingWithCoverage = true;
    }

    public function beginTest(string $className, string $methodName, string $fallbackFile): void
    {
        if (! $this->active) {
            return;
        }

        if ($this->captureCoverage && ! $this->driverAvailable()) {
            return;
        }

        if ($this->currentTestFile !== null) {
            return;
        }

        $file = $this->resolveTestFile($className, $fallbackFile);

        if ($file === null) {
            return;
        }

        if ($this->recordsTestFile instanceof Closure && ! ($this->recordsTestFile)($file)) {
            return;
        }

        $this->currentTestFile = $file;

        if ($this->watchPatterns()->isReadCaptureEnabled()) {
            ReadCapture::start($this);
        }

        if ($this->classUsesDatabase($className)) {
            $this->perTestUsesDatabase[$file] = true;
        }

        if (! $this->captureCoverage) {
            return;
        }

        if ($this->driver === 'pcov') {
            \pcov\clear();
            \pcov\start();

            return;
        }

        $this->driverStarted = ! \xdebug_code_coverage_started();

        if ($this->driverStarted) {
            \xdebug_start_code_coverage();
        }
    }

    public function endTestWithCoverage(): void
    {
        if ($this->recordingWithCoverage) {
            $this->endTest();
        }
    }

    public function endTest(): void
    {
        if (! $this->active || $this->currentTestFile === null) {
            return;
        }

        ReadCapture::stop();

        if (! $this->captureCoverage || ! $this->driverAvailable()) {
            $this->currentTestFile = null;

            return;
        }

        if ($this->driver === 'pcov') {
            \pcov\stop();

            $scope = $this->sourceScope();
            $filesToCollectCoverageFor = [];

            foreach (\pcov\waiting() as $file) {
                if (is_string($file) && $scope->contains($file)) {
                    $filesToCollectCoverageFor[] = $file;
                }
            }

            /** @var array<string, mixed> $data */
            $data = \pcov\collect(\pcov\inclusive, $filesToCollectCoverageFor);

            $coveredFiles = $this->filesWithExecutedLines($data);
        } else {
            /** @var array<string, mixed> $data */
            $data = \xdebug_get_code_coverage();

            if ($this->driverStarted) {
                \xdebug_stop_code_coverage(true);
            } else {
                $data = $this->withoutUnexecutedLines($data);
            }

            $scope = $this->sourceScope();

            foreach (array_keys($data) as $file) {
                if (! $scope->contains($file)) {
                    unset($data[$file]);
                }
            }

            $coveredFiles = $this->filesWithExecutedLines($data);
        }

        foreach ($coveredFiles as $sourceFile) {
            $this->perTestFiles[$this->currentTestFile][$sourceFile] = true;
        }

        $this->currentTestFile = null;
    }

    public function linkSource(string $sourceFile): void
    {
        if (! $this->active) {
            return;
        }

        if ($this->currentTestFile === null) {
            return;
        }

        if ($sourceFile === '') {
            return;
        }

        $this->perTestFiles[$this->currentTestFile][$sourceFile] = true;
    }

    public function linkRead(string $path): void
    {
        $real = realpath($path);

        if ($real === false || ! is_file($real) || ! $this->sourceScope()->contains($real)) {
            return;
        }

        $relative = $this->projectRelative($real);

        if ($relative !== null && $this->watchPatterns()->excludesRead($relative)) {
            return;
        }

        $this->linkSource($real);
    }

    private function projectRelative(string $realPath): ?string
    {
        $root = rtrim(TestSuite::getInstance()->rootPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if (! str_starts_with($realPath, $root)) {
            return null;
        }

        return str_replace(DIRECTORY_SEPARATOR, '/', substr($realPath, strlen($root)));
    }

    private function watchPatterns(): WatchPatterns
    {
        $watchPatterns = Container::getInstance()->get(WatchPatterns::class);
        assert($watchPatterns instanceof WatchPatterns);

        return $watchPatterns;
    }

    private function classUsesDatabase(string $className): bool
    {
        if (array_key_exists($className, $this->classUsesDatabaseCache)) {
            return $this->classUsesDatabaseCache[$className];
        }

        if (! class_exists($className, false)) {
            return $this->classUsesDatabaseCache[$className] = false;
        }

        $reflection = new ReflectionClass($className);

        do {
            if ($this->usesDatabaseTrait($reflection)) {
                return $this->classUsesDatabaseCache[$className] = true;
            }

            $reflection = $reflection->getParentClass();
        } while ($reflection !== false && ! $reflection->isInternal());

        return $this->classUsesDatabaseCache[$className] = false;
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     */
    private function usesDatabaseTrait(ReflectionClass $reflection): bool
    {
        return array_any(
            $reflection->getTraits(),
            fn (ReflectionClass $trait): bool => in_array($trait->getName(), self::DATABASE_TRAITS, true) || $this->usesDatabaseTrait($trait),
        );
    }

    public function linkTable(string $table): void
    {
        if (! $this->active) {
            return;
        }

        if ($this->currentTestFile === null) {
            return;
        }

        if ($table === '') {
            return;
        }

        $this->perTestTables[$this->currentTestFile][strtolower($table)] = true;
    }

    public function linkInertiaComponent(string $component): void
    {
        if (! $this->active) {
            return;
        }

        if ($this->currentTestFile === null) {
            return;
        }

        if ($component === '') {
            return;
        }

        $this->perTestInertiaComponents[$this->currentTestFile][$component] = true;
    }

    /** @return array<string, array<int, string>> */
    public function perTestFiles(): array
    {
        $out = [];

        foreach ($this->perTestFiles as $testFile => $sources) {
            $out[$testFile] = array_keys($sources);
        }

        return $out;
    }

    /** @return array<string, array<int, string>> */
    public function perTestTables(): array
    {
        $out = [];

        foreach ($this->perTestTables as $testFile => $tables) {
            $names = array_map(strval(...), array_keys($tables));
            sort($names);
            $out[$testFile] = $names;
        }

        return $out;
    }

    /** @return array<string, array<int, string>> */
    public function perTestInertiaComponents(): array
    {
        $out = [];

        foreach ($this->perTestInertiaComponents as $testFile => $components) {
            $names = Arr::stringKeys($components);
            sort($names);
            $out[$testFile] = $names;
        }

        return $out;
    }

    /** @return array<string, true> */
    public function perTestUsesDatabase(): array
    {
        return $this->perTestUsesDatabase;
    }

    private function resolveTestFile(string $className, string $fallbackFile): ?string
    {
        if (array_key_exists($className, $this->classFileCache)) {
            $file = $this->classFileCache[$className];
        } else {
            $file = $this->readPestFilename($className);
            $this->classFileCache[$className] = $file;
        }

        if ($file !== null) {
            return $file;
        }

        if ($fallbackFile !== '' && $fallbackFile !== 'unknown' && ! str_contains($fallbackFile, "eval()'d")) {
            return $fallbackFile;
        }

        return null;
    }

    private function readPestFilename(string $className): ?string
    {
        if (! class_exists($className, false)) {
            return null;
        }

        assert(property_exists($className, '__filename') && is_string($className::$__filename));

        return $className::$__filename;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function filesWithExecutedLines(array $data): array
    {
        $out = [];

        foreach ($data as $file => $lines) {
            if (! is_array($lines) || $lines === []) {
                continue;
            }
            $covered = [];
            foreach ($lines as $line => $count) {
                if (is_int($count) && $count > 0) {
                    $covered[] = $line;
                }
            }

            if ($covered === []) {
                continue;
            }

            $lineKeys = array_keys($lines);
            $reportsUnexecutedLines = count($covered) < count($lines);

            if ($reportsUnexecutedLines && count($covered) === 1 && $covered[0] === max($lineKeys)) {
                continue;
            }

            $out[] = $file;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array<int, mixed>>
     */
    private function withoutUnexecutedLines(array $data): array
    {
        return array_map(
            fn (mixed $lines): array => array_filter((array) $lines, fn (mixed $count): bool => $count > 0),
            $data,
        );
    }

    private function restrictCoverageToSourceScope(ConfigurationFile $configuration): void
    {
        if ($this->coverageFilterApplied || ! $this->driverAvailable() || $this->driver !== 'xdebug') {
            return;
        }

        $projectRoot = TestSuite::getInstance()->rootPath;
        $scope = $configuration->sourceScope($projectRoot);

        if (! $scope instanceof SourceScope) {
            return;
        }

        $excludedPaths = $scope->coverageExcludePaths($projectRoot);

        if ($excludedPaths === []) {
            return;
        }

        \xdebug_set_filter(\XDEBUG_FILTER_CODE_COVERAGE, \XDEBUG_PATH_EXCLUDE, $excludedPaths);

        $this->coverageFilterApplied = true;
    }

    private function sourceScope(): SourceScope
    {
        return $this->sourceScope ??= SourceScope::fromProjectRoot(TestSuite::getInstance()->rootPath);
    }

    public function reset(): void
    {
        ReadCapture::stop();

        if ($this->coverageFilterApplied) {
            \xdebug_set_filter(\XDEBUG_FILTER_CODE_COVERAGE, \XDEBUG_FILTER_NONE, []);
            $this->coverageFilterApplied = false;
        }

        $this->currentTestFile = null;
        $this->perTestFiles = [];
        $this->perTestTables = [];
        $this->perTestInertiaComponents = [];
        $this->perTestUsesDatabase = [];
        $this->classFileCache = [];
        $this->classUsesDatabaseCache = [];
        $this->sourceScope = null;
        $this->configuration = null;
        $this->recordsTestFile = null;
        $this->active = false;
        $this->captureCoverage = false;
        $this->recordingWithCoverage = false;
        $this->driverStarted = false;
    }
}
