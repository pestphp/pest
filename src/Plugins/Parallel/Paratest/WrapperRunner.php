<?php

declare(strict_types=1);

namespace Pest\Plugins\Parallel\Paratest;

use const DIRECTORY_SEPARATOR;

use NunoMaduro\Collision\Adapters\Phpunit\Support\ResultReflection;
use ParaTest\JUnit\LogMerger;
use ParaTest\JUnit\Writer;
use ParaTest\Options;
use ParaTest\RunnerInterface;
use ParaTest\TestDox\TestDoxResultsMerger;
use ParaTest\WrapperRunner\MissingResultsException;
use ParaTest\WrapperRunner\SuiteLoader;
use ParaTest\WrapperRunner\WrapperWorker;
use Pest\Plugins\Parallel;
use Pest\Plugins\Parallel\Support\ConfiguredOrder;
use Pest\Plugins\Parallel\Support\SlowestFirst;
use Pest\Plugins\Shard;
use Pest\Plugins\Tia;
use Pest\Result;
use Pest\Support\Container;
use Pest\TestSuite;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\Test\AfterLastTestMethodFailed;
use PHPUnit\Event\TestRunner\WarningTriggered;
use PHPUnit\Logging\TestDox\HtmlRenderer as TestDoxHtmlRenderer;
use PHPUnit\Logging\TestDox\PlainTextRenderer as TestDoxPlainTextRenderer;
use PHPUnit\Logging\TestDox\TestResultCollection as TestDoxResultCollection;
use PHPUnit\Runner\CodeCoverage;
use PHPUnit\Runner\TestRunHistory\DefaultTestRunHistory;
use PHPUnit\TestRunner\TestResult\Facade as TestResultFacade;
use PHPUnit\TestRunner\TestResult\TestResult;
use PHPUnit\TextUI\Configuration\CodeCoverageFilterRegistry;
use PHPUnit\TextUI\Output\DefaultPrinter;
use PHPUnit\Util\ExcludeList;
use ReflectionProperty;
use RuntimeException;
use SebastianBergmann\CodeCoverage\Node\Builder;
use SebastianBergmann\CodeCoverage\Serialization\Merger;
use SebastianBergmann\CodeCoverage\StaticAnalysis\FileAnalyser;
use SebastianBergmann\CodeCoverage\StaticAnalysis\ParsingSourceAnalyser;
use SebastianBergmann\Timer\Timer;
use SplFileInfo;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\PhpExecutableFinder;

use function array_filter;
use function array_merge;
use function array_merge_recursive;
use function array_shift;
use function assert;
use function bin2hex;
use function count;
use function dirname;
use function file_get_contents;
use function filesize;
use function is_file;
use function max;
use function mkdir;
use function random_bytes;
use function realpath;
use function rmdir;
use function sprintf;
use function str_starts_with;
use function unlink;
use function unserialize;
use function usleep;

/**
 * @internal
 */
final class WrapperRunner implements RunnerInterface
{
    public const string DO_NOT_RECORD_TEST_RUN_HISTORY = 'DO_NOT_RECORD_TEST_RUN_HISTORY';

    public static ?TestResult $result = null;

    private const int CYCLE_SLEEP = 1000;

    private readonly ResultPrinter $printer;

    private readonly Timer $timer;

    /** @var list<non-empty-list<non-empty-string>> */
    private array $pending = [];

    /** @var array<positive-int,WrapperWorker> */
    private array $workers = [];

    /** @var array<int,int> */
    private array $batches = [];

    /** @var array<non-empty-string,true> */
    private array $requiredTestResultFiles = [];

    /** @var array<non-empty-string,true> */
    private array $requiredCoverageFiles = [];

    /** @var list<SplFileInfo> */
    private array $statusFiles = [];

    /** @var list<SplFileInfo> */
    private array $progressFiles = [];

    /** @var list<SplFileInfo> */
    private array $unexpectedOutputFiles = [];

    /** @var list<SplFileInfo> */
    private array $resultCacheFiles = [];

    /** @var list<SplFileInfo> */
    private array $testResultFiles = [];

    /** @var list<SplFileInfo> */
    private array $coverageFiles = [];

    /** @var list<SplFileInfo> */
    private array $junitFiles = [];

    /** @var list<SplFileInfo> */
    private array $teamcityFiles = [];

    /** @var list<SplFileInfo> */
    private array $testdoxFiles = [];

    /** @var non-empty-string[] */
    private readonly array $parameters;

    private readonly StopConditions $stopConditions;

    private CodeCoverageFilterRegistry $codeCoverageFilterRegistry;

    /** @var non-empty-string */
    private string $runTmpDir;

    public function __construct(
        private readonly Options $options,
        private readonly OutputInterface $output
    ) {
        $this->printer = new ResultPrinter($output, $options);
        $this->timer = new Timer;
        $this->stopConditions = new StopConditions($options->configuration);

        $wrapper = realpath(
            dirname(__DIR__, 4).DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'worker.php',
        );
        assert($wrapper !== false);
        $phpFinder = new PhpExecutableFinder;
        $phpBin = $phpFinder->find(false);
        assert($phpBin !== false);
        $parameters = [$phpBin];
        $parameters = array_merge($parameters, $phpFinder->findArguments());

        if ($options->passthruPhp !== null) {
            $parameters = array_merge($parameters, $options->passthruPhp);
        }

        /** @var array<int, non-empty-string> $parameters */
        $parameters = $this->handleLaravelHerd($parameters);
        $parameters = $this->handleTia($parameters);

        $parameters[] = $wrapper;
        $parameters[] = '--test-directory='.TestSuite::getInstance()->testPath;

        if (is_string($GLOBALS['_composer_autoload_path'] ?? null)) {
            $parameters[] = '--composer-autoload='.$GLOBALS['_composer_autoload_path'];
        }

        $this->parameters = $parameters;
        $this->codeCoverageFilterRegistry = new CodeCoverageFilterRegistry;
    }

    public function run(): int
    {
        $directory = dirname(__DIR__);
        ExcludeList::addDirectory($directory);
        $suiteLoader = new SuiteLoader(
            $this->options,
            $this->output,
            $this->codeCoverageFilterRegistry,
        );
        $this->pending = $this->slowestFirst($this->configuredOrder($this->getTestFiles($suiteLoader)));

        $result = TestResultFacade::result();

        $this->timer->start();

        $this->runTmpDir = $this->createRunTmpDir();
        $this->startWorkers();
        $this->assignAllPendingTests();
        $this->waitForAllToFinish();

        return $this->complete($result);
    }

    /**
     * @param  array<string>  $parameters
     * @return array<string>
     */
    private function handleLaravelHerd(array $parameters): array
    {
        if (isset($_ENV['HERD_DEBUG_INI'])) {
            return array_merge($parameters, ['-c', $_ENV['HERD_DEBUG_INI']]);
        }

        return $parameters;
    }

    /**
     * @param  array<int, non-empty-string>  $parameters
     * @return array<int, non-empty-string>
     */
    private function handleTia(array $parameters): array
    {
        if (! Tia::recordsEdgesInWorkers()) {
            return $parameters;
        }

        return array_merge($parameters, ['-d', 'pcov.directory='.TestSuite::getInstance()->rootPath]);
    }

    /** @return non-empty-string */
    private function createRunTmpDir(): string
    {
        $runTmpDir = sprintf(
            '%s%sparatest_%s',
            $this->options->tmpDir,
            DIRECTORY_SEPARATOR,
            bin2hex(random_bytes(16)),
        );

        if (! @mkdir($runTmpDir, 0700)) {
            throw new RuntimeException(sprintf('Unable to create the private temporary directory [%s].', $runTmpDir));
        }

        return $runTmpDir;
    }

    /**
     * @param  list<non-empty-list<non-empty-string>>  $groups
     * @return list<non-empty-list<non-empty-string>>
     */
    private function configuredOrder(array $groups): array
    {
        $sortedTestSuite = TestSuite::getInstance()->sortedTestSuite;
        TestSuite::getInstance()->sortedTestSuite = null;

        return $sortedTestSuite === null
            ? $groups
            : ConfiguredOrder::fromTestSuite($sortedTestSuite)->order($groups);
    }

    /**
     * @param  list<non-empty-list<non-empty-string>>  $groups
     * @return list<non-empty-list<non-empty-string>>
     */
    private function slowestFirst(array $groups): array
    {
        $configuration = $this->options->configuration;

        $orderGiven = isset($this->options->phpunitOptions['order-by'])
            || ($configuration->hasConfigurationFile() && SlowestFirst::configurationDeclaresExecutionOrder($configuration->configurationFile()));

        if (! SlowestFirst::appliesTo($orderGiven, $configuration->executionOrder(), $configuration->executionOrderDefects())) {
            return $groups;
        }

        $shard = Container::getInstance()->get(Shard::class);
        assert($shard instanceof Shard);

        return SlowestFirst::fromClassTimings($shard->timingsByClass())->order($groups);
    }

    private function startWorkers(): void
    {
        for ($token = 1; $token <= $this->options->processes; $token++) {
            $this->startWorker($token);
        }
    }

    private function assignAllPendingTests(): void
    {
        $batchSize = $this->options->maxBatchSize;

        while (count($this->pending) > 0 && count($this->workers) > 0) {
            foreach ($this->workers as $token => $worker) {
                if (! $worker->isRunning()) {
                    throw $worker->getWorkerCrashedException();
                }

                if (! $worker->isFree()) {
                    continue;
                }

                $this->flushWorker($worker);

                if ($this->stopConditions->shouldStop()) {
                    $this->pending = [];

                    break;
                }

                if ($batchSize !== 0 && $this->batches[$token] >= $batchSize) {
                    $this->destroyWorker($token);
                    $worker = $this->startWorker($token);
                }

                if (($pending = array_shift($this->pending)) !== null) {
                    $worker->assign($pending);
                    $this->batches[$token] += count($pending);
                }
            }

            usleep(self::CYCLE_SLEEP);
        }
    }

    private function flushWorker(WrapperWorker $worker): void
    {
        if ($worker->hasExecutedTests()) {
            $testResultFile = $worker->testResultFile->getPathname();

            if ($testResultFile !== '') {
                $this->requiredTestResultFiles[$testResultFile] = true;
                $this->stopConditions->read($testResultFile.'.stop');
            }

            if (isset($worker->coverageFile) && $worker->coverageFile->getPathname() !== '') {
                $this->requiredCoverageFiles[$worker->coverageFile->getPathname()] = true;
            }
        }

        $this->printer->printFeedback(
            $worker->progressFile,
            $worker->unexpectedOutputFile,
            $worker->teamcityFile ?? null,
        );
        $worker->reset();
    }

    private function waitForAllToFinish(): void
    {
        $stopped = [];
        while (count($this->workers) > 0) {
            foreach ($this->workers as $index => $worker) {
                if ($worker->isRunning()) {
                    if (! isset($stopped[$index]) && $worker->isFree()) {
                        $worker->stop();
                        $stopped[$index] = true;
                    }

                    continue;
                }

                if (! $worker->isFree()) {
                    throw $worker->getWorkerCrashedException();
                }

                $this->flushWorker($worker);
                unset($this->workers[$index]);
            }

            usleep(self::CYCLE_SLEEP);
        }
    }

    /** @param  positive-int  $token */
    private function startWorker(int $token): WrapperWorker
    {
        $worker = new WrapperWorker(
            $this->output,
            $this->options,
            $this->parameters,
            $token,
            $this->runTmpDir,
        );
        $worker->start();
        $this->batches[$token] = 0;

        $this->statusFiles[] = $worker->statusFile;
        $this->progressFiles[] = $worker->progressFile;
        $this->unexpectedOutputFiles[] = $worker->unexpectedOutputFile;
        $this->testResultFiles[] = $worker->testResultFile;

        if (isset($worker->resultCacheFile)) {
            $this->resultCacheFiles[] = $worker->resultCacheFile;
        }

        if (isset($worker->junitFile)) {
            $this->junitFiles[] = $worker->junitFile;
        }

        if (isset($worker->coverageFile)) {
            $this->coverageFiles[] = $worker->coverageFile;
        }

        if (isset($worker->teamcityFile)) {
            $this->teamcityFiles[] = $worker->teamcityFile;
        }

        if (isset($worker->testdoxFile)) {
            $this->testdoxFiles[] = $worker->testdoxFile;
        }

        return $this->workers[$token] = $worker;
    }

    private function destroyWorker(int $token): void
    {
        $this->workers[$token]->stop();
        while ($this->workers[$token]->isRunning()) {
            usleep(self::CYCLE_SLEEP);
        }

        unset($this->workers[$token]);
    }

    private function complete(TestResult $testResultSum): int
    {
        $missingTestResultFiles = [];

        foreach ($this->requiredTestResultFiles as $filePath => $true) {
            if (is_file($filePath)) {
                continue;
            }

            $missingTestResultFiles[] = $filePath;
        }

        if ($missingTestResultFiles !== []) {
            throw MissingResultsException::create($missingTestResultFiles, 'test_result');
        }

        foreach ($this->testResultFiles as $testResultFile) {
            if (! $testResultFile->isFile()) {
                continue;
            }

            $contents = file_get_contents($testResultFile->getPathname());
            assert($contents !== false);
            $testResult = unserialize($contents);
            assert($testResult instanceof TestResult);

            /** @var list<AfterLastTestMethodFailed> $failedEvents */
            $failedEvents = array_merge_recursive($testResultSum->testFailedEvents(), $testResult->testFailedEvents());

            $testResultSum = new TestResult(
                ResultReflection::numberOfTests($testResultSum) + self::numberOfTestsSeenByWorker($testResult),
                $testResultSum->numberOfTestsRun() + $testResult->numberOfTestsRun(),
                $testResultSum->numberOfAssertions() + $testResult->numberOfAssertions(),
                array_merge_recursive($testResultSum->testErroredEvents(), $testResult->testErroredEvents()),
                $failedEvents,
                array_merge_recursive($testResultSum->testConsideredRiskyEvents(), $testResult->testConsideredRiskyEvents()),
                array_merge_recursive($testResultSum->testSuiteSkippedEvents(), $testResult->testSuiteSkippedEvents()),
                array_merge_recursive($testResultSum->testSkippedEvents(), $testResult->testSkippedEvents()),
                array_merge_recursive($testResultSum->testMarkedIncompleteEvents(), $testResult->testMarkedIncompleteEvents()),
                array_merge_recursive($testResultSum->testTriggeredPhpunitDeprecationEvents(), $testResult->testTriggeredPhpunitDeprecationEvents()),
                array_merge_recursive($testResultSum->testTriggeredPhpunitErrorEvents(), $testResult->testTriggeredPhpunitErrorEvents()),
                array_merge_recursive($testResultSum->testTriggeredPhpunitNoticeEvents(), $testResult->testTriggeredPhpunitNoticeEvents()),
                array_merge_recursive($testResultSum->testTriggeredPhpunitWarningEvents(), $testResult->testTriggeredPhpunitWarningEvents()),
                array_merge($testResultSum->testRunnerTriggeredDeprecationEvents(), $testResult->testRunnerTriggeredDeprecationEvents()),
                array_merge($testResultSum->testRunnerTriggeredNoticeEvents(), $testResult->testRunnerTriggeredNoticeEvents()),
                array_merge($testResultSum->testRunnerTriggeredWarningEvents(), $testResult->testRunnerTriggeredWarningEvents()),
                array_merge($testResultSum->testRunnerTriggeredIssueDeprecationEvents(), $testResult->testRunnerTriggeredIssueDeprecationEvents()),
                array_merge($testResultSum->testRunnerTriggeredIssueErrorEvents(), $testResult->testRunnerTriggeredIssueErrorEvents()),
                array_merge($testResultSum->testRunnerTriggeredIssueNoticeEvents(), $testResult->testRunnerTriggeredIssueNoticeEvents()),
                array_merge($testResultSum->testRunnerTriggeredIssuePhpDeprecationEvents(), $testResult->testRunnerTriggeredIssuePhpDeprecationEvents()),
                array_merge($testResultSum->testRunnerTriggeredIssuePhpNoticeEvents(), $testResult->testRunnerTriggeredIssuePhpNoticeEvents()),
                array_merge($testResultSum->testRunnerTriggeredIssuePhpWarningEvents(), $testResult->testRunnerTriggeredIssuePhpWarningEvents()),
                array_merge($testResultSum->testRunnerTriggeredIssueWarningEvents(), $testResult->testRunnerTriggeredIssueWarningEvents()),
                array_merge($testResultSum->errors(), $testResult->errors()),
                array_merge($testResultSum->deprecations(), $testResult->deprecations()),
                array_merge($testResultSum->notices(), $testResult->notices()),
                array_merge($testResultSum->warnings(), $testResult->warnings()),
                array_merge($testResultSum->phpDeprecations(), $testResult->phpDeprecations()),
                array_merge($testResultSum->phpNotices(), $testResult->phpNotices()),
                array_merge($testResultSum->phpWarnings(), $testResult->phpWarnings()),
                $testResultSum->numberOfIssuesIgnoredByBaseline() + $testResult->numberOfIssuesIgnoredByBaseline(),
                self::numberOfDeprecationsByTrigger($testResultSum, $testResult),
                array_merge($testResultSum->retriedTests(), $testResult->retriedTests()),
            );
        }

        $testResultSum = new TestResult(
            ResultReflection::numberOfTests($testResultSum),
            $testResultSum->numberOfTestsRun(),
            $testResultSum->numberOfAssertions(),
            $testResultSum->testErroredEvents(),
            $testResultSum->testFailedEvents(),
            $testResultSum->testConsideredRiskyEvents(),
            $testResultSum->testSuiteSkippedEvents(),
            $testResultSum->testSkippedEvents(),
            $testResultSum->testMarkedIncompleteEvents(),
            $testResultSum->testTriggeredPhpunitDeprecationEvents(),
            $testResultSum->testTriggeredPhpunitErrorEvents(),
            $testResultSum->testTriggeredPhpunitNoticeEvents(),
            $testResultSum->testTriggeredPhpunitWarningEvents(),
            $testResultSum->testRunnerTriggeredDeprecationEvents(),
            $testResultSum->testRunnerTriggeredNoticeEvents(),
            array_values(array_filter(
                $testResultSum->testRunnerTriggeredWarningEvents(),
                fn (WarningTriggered $event): bool => ! str_contains($event->message(), 'No tests found in class')
            )),
            $testResultSum->testRunnerTriggeredIssueDeprecationEvents(),
            $testResultSum->testRunnerTriggeredIssueErrorEvents(),
            $testResultSum->testRunnerTriggeredIssueNoticeEvents(),
            $testResultSum->testRunnerTriggeredIssuePhpDeprecationEvents(),
            $testResultSum->testRunnerTriggeredIssuePhpNoticeEvents(),
            $testResultSum->testRunnerTriggeredIssuePhpWarningEvents(),
            $testResultSum->testRunnerTriggeredIssueWarningEvents(),
            $testResultSum->errors(),
            $testResultSum->deprecations(),
            $testResultSum->notices(),
            $testResultSum->warnings(),
            $testResultSum->phpDeprecations(),
            $testResultSum->phpNotices(),
            $testResultSum->phpWarnings(),
            $testResultSum->numberOfIssuesIgnoredByBaseline(),
            self::numberOfDeprecationsByTrigger($testResultSum),
            $testResultSum->retriedTests(),
        );

        self::$result = $testResultSum;

        if ($this->options->configuration->recordTestRunHistory() && Parallel::getGlobal(self::DO_NOT_RECORD_TEST_RUN_HISTORY) !== true) {
            $resultCacheSum = new DefaultTestRunHistory($this->options->configuration->testRunHistoryFile());
            foreach ($this->resultCacheFiles as $resultCacheFile) {
                $resultCache = new DefaultTestRunHistory($resultCacheFile->getPathname());
                $resultCache->load();

                $resultCacheSum->mergeWith($resultCache);
            }

            $resultCacheSum->persist();
        }

        $testdoxResults = (new TestDoxResultsMerger)->getResultsFromTestdoxFiles($this->testdoxFiles);

        $this->printer->printResults(
            $testResultSum,
            $this->teamcityFiles,
            $testdoxResults,
            $this->timer->stop(),
        );
        $this->generateCodeCoverageReports();
        $this->generateLogs();
        $this->generateTestDoxLogs($testdoxResults);

        $exitcode = Result::exitCode($this->options->configuration, $testResultSum);

        $this->clearFiles($this->statusFiles);
        $this->clearFiles($this->progressFiles);
        $this->clearFiles($this->unexpectedOutputFiles);

        foreach ($this->testResultFiles as $file) {
            $this->clearFiles([$file, new SplFileInfo($file->getPathname().'.stop')]);
        }

        $this->clearFiles($this->resultCacheFiles);
        $this->clearFiles($this->coverageFiles);
        $this->clearFiles($this->junitFiles);
        $this->clearFiles($this->teamcityFiles);
        $this->clearFiles($this->testdoxFiles);
        rmdir($this->runTmpDir);

        return $exitcode;
    }

    private static function numberOfTestsSeenByWorker(TestResult $result): int
    {
        return max(ResultReflection::numberOfTests($result), $result->numberOfTestsRun());
    }

    /**
     * @return array{self: non-negative-int, direct: non-negative-int, indirect: non-negative-int, unknown: non-negative-int}
     */
    private static function numberOfDeprecationsByTrigger(TestResult ...$results): array
    {
        $self = $direct = $indirect = $unknown = 0;

        foreach ($results as $result) {
            $self += max(0, $result->numberOfSelfDeprecations());
            $direct += max(0, $result->numberOfDirectDeprecations());
            $indirect += max(0, $result->numberOfIndirectDeprecations());
            $unknown += max(0, $result->numberOfDeprecationsWithUnknownTrigger());
        }

        return [
            'self' => $self,
            'direct' => $direct,
            'indirect' => $indirect,
            'unknown' => $unknown,
        ];
    }

    private function generateCodeCoverageReports(): void
    {
        if ($this->coverageFiles === []) {
            return;
        }

        $missingCoverageFiles = [];

        foreach ($this->requiredCoverageFiles as $filePath => $true) {
            if (is_file($filePath) && filesize($filePath) !== 0) {
                continue;
            }

            $missingCoverageFiles[] = $filePath;
        }

        if ($missingCoverageFiles !== []) {
            throw MissingResultsException::create($missingCoverageFiles, 'coverage');
        }

        $coverageManager = new CodeCoverage(EventFacade::emitter());
        $coverageManager->init(
            $this->options->configuration,
            $this->codeCoverageFilterRegistry,
            false,
        );
        if (! $coverageManager->isActive()) {
            $this->output->writeln([
                '',
                '  <fg=black;bg=yellow;options=bold> WARN </> No code coverage driver is available.</>',
                '',
            ]);

            return;
        }
        $coverageFiles = [];
        foreach ($this->coverageFiles as $fileInfo) {
            $realPath = $fileInfo->getRealPath();
            if ($realPath !== false && $realPath !== '') {
                $coverageFiles[] = $realPath;
            }
        }
        $serializedCoverage = (new Merger)->merge($coverageFiles);

        $report = (new Builder(new FileAnalyser(new ParsingSourceAnalyser, false, false)))->build(
            $serializedCoverage['codeCoverage'],
            $serializedCoverage['testResults'],
            $serializedCoverage['basePath'],
        );
        $codeCoverage = $coverageManager->codeCoverage();
        $codeCoverage->excludeUncoveredFiles();

        $mergedData = $serializedCoverage['codeCoverage'];
        $basePath = $serializedCoverage['basePath'];
        if ($basePath !== '') {
            foreach ($mergedData->coveredFiles() as $relativePath) {
                $mergedData->renameFile($relativePath, $basePath.DIRECTORY_SEPARATOR.$relativePath);
            }
        }
        $codeCoverage->setData($mergedData);
        $codeCoverage->setTests($serializedCoverage['testResults']);
        (new ReflectionProperty(\SebastianBergmann\CodeCoverage\CodeCoverage::class, 'cachedReport'))->setValue($codeCoverage, $report);

        $coverageManager->generateReports(
            $this->printer->printer,
            $this->options->configuration,
        );
    }

    private function generateLogs(): void
    {
        if ($this->junitFiles === []) {
            return;
        }

        $testSuite = (new LogMerger)->merge($this->junitFiles);
        assert($testSuite instanceof \ParaTest\JUnit\TestSuite);
        (new Writer)->write(
            $testSuite,
            $this->options->configuration->logfileJunit(),
        );
    }

    /** @param  array<class-string, TestDoxResultCollection>  $testdoxResults */
    private function generateTestDoxLogs(array $testdoxResults): void
    {
        if ($this->options->configuration->hasLogfileTestdoxText()) {
            DefaultPrinter::from($this->options->configuration->logfileTestdoxText())
                ->print((new TestDoxPlainTextRenderer)->render($testdoxResults));
        }

        if ($this->options->configuration->hasLogfileTestdoxHtml()) {
            DefaultPrinter::from($this->options->configuration->logfileTestdoxHtml())
                ->print((new TestDoxHtmlRenderer)->render($testdoxResults));
        }
    }

    /** @param  list<SplFileInfo>  $files */
    private function clearFiles(array $files): void
    {
        foreach ($files as $file) {
            if (! $file->isFile()) {
                continue;
            }

            unlink($file->getPathname());
        }
    }

    /**
     * @return list<non-empty-list<non-empty-string>>
     */
    private function getTestFiles(SuiteLoader $suiteLoader): array
    {
        /** @var array<non-empty-string, true> $files */
        $files = [];

        /** @var list<non-empty-list<non-empty-string>> $groups */
        $groups = [];

        foreach ($suiteLoader->tests as $tests) {
            $group = [];

            foreach (array_filter(
                $tests,
                fn (string $filename): bool => ! str_ends_with($filename, "eval()'d code")
            ) as $filename) {
                $resolved = realpath($filename) ?: $filename;

                if (! isset($files[$resolved])) {
                    $files[$resolved] = true;
                    $group[] = $resolved;
                }
            }

            if ($group !== []) {
                $groups[] = $group;
            }
        }

        foreach (TestSuite::getInstance()->tests->getFilenames() as $filename) {
            if ($filename !== '' && $this->shouldIncludeBootstrappedTestFile($filename)) {
                $resolved = realpath($filename)
                    ?: realpath($this->options->cwd.DIRECTORY_SEPARATOR.$filename)
                    ?: $filename;

                if (! isset($files[$resolved])) {
                    $files[$resolved] = true;
                    $groups[] = [$resolved];
                }
            }
        }

        return $groups;
    }

    private function shouldIncludeBootstrappedTestFile(string $filename): bool
    {
        if (! $this->options->configuration->hasCliArguments()) {
            return true;
        }

        $resolvedFilename = realpath($filename);

        if ($resolvedFilename === false) {
            $resolvedFilename = realpath($this->options->cwd.DIRECTORY_SEPARATOR.$filename);
        }

        if ($resolvedFilename === false) {
            return false;
        }

        foreach ($this->options->configuration->cliArguments() as $path) {
            $resolvedPath = realpath($path);

            if ($resolvedPath === false) {
                continue;
            }

            if ($resolvedFilename === $resolvedPath) {
                return true;
            }

            if (is_dir($resolvedPath) && str_starts_with($resolvedFilename, $resolvedPath.DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
