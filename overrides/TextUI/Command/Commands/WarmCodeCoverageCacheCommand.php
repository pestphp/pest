<?php

declare(strict_types=1);

/*
 * This file is part of PHPUnit.
 *
 * (c) Sebastian Bergmann <sebastian@phpunit.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PHPUnit\TextUI\Command;

use const PHP_EOL;

use PHPUnit\Runner\CodeCoverage;
use PHPUnit\TextUI\Configuration\CodeCoverageFilterRegistry;
use PHPUnit\TextUI\Configuration\Configuration;
use PHPUnit\TextUI\Configuration\NoCoverageCacheDirectoryException;
use PHPUnit\Util\Filesystem;
use SebastianBergmann\CodeCoverage\StaticAnalysis\CacheWarmer;
use SebastianBergmann\Timer\NoActiveTimerException;
use SebastianBergmann\Timer\Timer;

use function sprintf;

/**
 * @internal This class is not covered by the backward compatibility promise for PHPUnit
 */
final readonly class WarmCodeCoverageCacheCommand implements Command
{
    private Configuration $configuration;

    private CodeCoverageFilterRegistry $codeCoverageFilterRegistry;

    public function __construct(Configuration $configuration, CodeCoverageFilterRegistry $codeCoverageFilterRegistry)
    {
        $this->configuration = $configuration;
        $this->codeCoverageFilterRegistry = $codeCoverageFilterRegistry;
    }

    /**
     * @throws NoActiveTimerException
     * @throws NoCoverageCacheDirectoryException
     */
    public function execute(): Result
    {
        if (! $this->configuration->hasCoverageCacheDirectory()) {
            return Result::from(
                'Cache for static analysis has not been configured'.PHP_EOL,
                Result::FAILURE,
            );
        }

        $this->codeCoverageFilterRegistry->init($this->configuration, true);

        if (! $this->codeCoverageFilterRegistry->configured()) {
            return Result::from(
                'Filter for code coverage has not been configured'.PHP_EOL,
                Result::FAILURE,
            );
        }

        $directory = $this->configuration->coverageCacheDirectory();

        if (! Filesystem::createDirectory($directory) || ! Filesystem::isWritableDirectory($directory)) {
            return Result::from(
                sprintf(
                    'Directory "%s" for the cache for static analysis cannot be created or written to'.PHP_EOL,
                    $directory,
                ),
                Result::FAILURE,
            );
        }

        $timer = new Timer;
        $timer->start();

        $filter = $this->codeCoverageFilterRegistry->get();

        (new CacheWarmer)->warmCache(
            $directory,
            ! $this->configuration->disableCodeCoverageIgnore(),
            $this->configuration->ignoreDeprecatedCodeUnitsFromCodeCoverage(),
            $filter,
            CodeCoverage::instance()->executableLinesClassifier($this->configuration, $filter),
        );

        return Result::from();
    }
}
