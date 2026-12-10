<?php

declare(strict_types=1);

namespace Pest\Plugins\Tia;

use Closure;
use Pest\Support\Arr;
use Pest\Support\Container;
use Pest\TestSuite;
use ReflectionClass;

/**
 * @internal
 */
final class Recorder
{
    private ?string $currentTestFile = null;

    /** @var array<string, array<string, true>> */
    private array $perTestFiles = [];

    /** @var array<string, array<string, true>> */
    private array $perTestTables = [];

    /** @var array<string, array<string, true>> */
    private array $perTestInertiaComponents = [];

    /** @var array<string, true> */
    private array $perTestUsesDatabase = [];

    /** @var array<string, true> */
    private array $perTestMigratesDatabase = [];

    /** @var array<string, true> */
    private array $processSetupTables = [];

    private bool $currentTestSharesProcessDatabase = false;

    /** @var array<string, string|null> */
    private array $classFileCache = [];

    /** @var array<string, array<string, true>> */
    private array $classTraitsCache = [];

    private const string REFRESH_DATABASE = 'Illuminate\\Foundation\\Testing\\RefreshDatabase';

    private const string DATABASE_MIGRATIONS = 'Illuminate\\Foundation\\Testing\\DatabaseMigrations';

    private const string DATABASE_TRUNCATION = 'Illuminate\\Foundation\\Testing\\DatabaseTruncation';

    private const string DATABASE_TRANSACTIONS = 'Illuminate\\Foundation\\Testing\\DatabaseTransactions';

    private bool $active = false;

    private bool $captureCoverage = false;

    private bool $driverChecked = false;

    private bool $driverAvailable = false;

    private string $driver = 'none';

    private ?SourceScope $sourceScope = null;

    private bool $coverageFilterApplied = false;

    /** @var (Closure(string): bool)|null */
    private ?Closure $recordsTestFile = null;

    public function activate(?ConfigurationFile $configuration = null): void
    {
        $this->active = true;
        $this->captureCoverage = true;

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

        $traits = $this->classTraits($className);
        $this->currentTestSharesProcessDatabase = isset($traits[self::REFRESH_DATABASE]) || isset($traits[self::DATABASE_TRUNCATION]);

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

        if ($this->currentTestSharesProcessDatabase || isset($traits[self::DATABASE_MIGRATIONS])) {
            $this->perTestMigratesDatabase[$file] = true;
        }

        if (isset($this->perTestMigratesDatabase[$file]) || isset($traits[self::DATABASE_TRANSACTIONS])) {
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

        \xdebug_start_code_coverage();
    }

    public function endTest(): void
    {
        $this->currentTestSharesProcessDatabase = false;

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
            \xdebug_stop_code_coverage(true);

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

    /**
     * @return array<string, true>
     */
    private function classTraits(string $className): array
    {
        if (array_key_exists($className, $this->classTraitsCache)) {
            return $this->classTraitsCache[$className];
        }

        if (! class_exists($className, false)) {
            return $this->classTraitsCache[$className] = [];
        }

        $traits = [];
        $pending = [];
        $reflection = new ReflectionClass($className);

        do {
            $pending = [...$pending, ...$reflection->getTraits()];
            $reflection = $reflection->getParentClass();
        } while ($reflection !== false && ! $reflection->isInternal());

        while ($pending !== []) {
            $trait = array_pop($pending);

            if (isset($traits[$trait->getName()])) {
                continue;
            }

            $traits[$trait->getName()] = true;
            $pending = [...$pending, ...$trait->getTraits()];
        }

        return $this->classTraitsCache[$className] = $traits;
    }

    public function linkTable(string $table, bool $duringProcessDatabaseSetup = false): void
    {
        if (! $this->active) {
            return;
        }

        if ($table === '') {
            return;
        }

        if ($duringProcessDatabaseSetup && $this->currentTestSharesProcessDatabase) {
            $this->processSetupTables[strtolower($table)] = true;
        }

        if ($this->currentTestFile === null) {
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

        $databaseTests = $this->perTestUsesDatabase + array_fill_keys(array_keys($this->perTestTables), true);

        foreach (array_keys($databaseTests) as $testFile) {
            $tables = ($this->perTestTables[$testFile] ?? []) + $this->processSetupTables;

            if (isset($this->perTestMigratesDatabase[$testFile])) {
                $tables[Graph::MIGRATING_TEST_MARKER] = true;
            }

            if ($tables === []) {
                continue;
            }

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
        $this->perTestMigratesDatabase = [];
        $this->processSetupTables = [];
        $this->currentTestSharesProcessDatabase = false;
        $this->classFileCache = [];
        $this->classTraitsCache = [];
        $this->sourceScope = null;
        $this->recordsTestFile = null;
        $this->active = false;
        $this->captureCoverage = false;
    }
}
