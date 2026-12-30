<?php

declare(strict_types=1);

namespace Pest\Restarters;

use Composer\XdebugHandler\XdebugHandler;
use Pest\Contracts\Restarter;
use Pest\Plugins\Parallel;
use Pest\Plugins\Tia;
use Pest\Plugins\Tia\ConfigurationFile;
use Pest\Plugins\Tia\Fingerprint;
use Pest\Plugins\Tia\Graph;
use Pest\Plugins\Tia\Storage;
use Pest\Support\Container;

/**
 * @internal
 */
final class XdebugRestarter implements Restarter
{
    /**
     * @param  array<int, string>  $arguments
     */
    public function maybeRestart(string $projectRoot, array $arguments): void
    {
        if (! class_exists(XdebugHandler::class)) {
            return;
        }

        if (! extension_loaded('xdebug')) {
            return;
        }

        if (! $this->xdebugIsCoverageOnly()) {
            return;
        }

        if (! $this->runLooksDroppable($arguments, $projectRoot)) {
            return;
        }

        new XdebugHandler('pest')->check();
    }

    private function xdebugIsCoverageOnly(): bool
    {
        if (! function_exists('xdebug_info')) {
            return false;
        }

        $modes = @xdebug_info('mode');

        if (! is_array($modes)) {
            return false;
        }

        $modes = array_values(array_filter($modes, is_string(...)));

        if ($modes === []) {
            return true;
        }

        return $modes === ['coverage'];
    }

    /**
     * @param  array<int, string>  $arguments
     */
    private function runLooksDroppable(array $arguments, string $projectRoot): bool
    {
        foreach ($arguments as $value) {
            if ($value === '--coverage'
                || str_starts_with($value, '--coverage=')
                || str_starts_with($value, '--coverage-')) {
                return false;
            }

            if ($value === '--fresh') {
                return false;
            }
        }

        if (Tia::isMutationRun($arguments)) {
            return false;
        }

        if (Parallel::isWorker()) {
            return Tia::workersReplayWithoutRecording() && ! $this->workerWritesCoverageReport($arguments);
        }

        if (! Tia::isEnabledForRun($arguments)) {
            return false;
        }

        return $this->tiaWillReplay($projectRoot, $arguments);
    }

    /**
     * @param  array<int, string>  $arguments
     */
    private function tiaWillReplay(string $projectRoot, array $arguments): bool
    {
        $path = Storage::tempDir($projectRoot).DIRECTORY_SEPARATOR.Tia::KEY_GRAPH;

        if (! is_file($path)) {
            return false;
        }

        $json = @file_get_contents($path);

        if ($json === false) {
            return false;
        }

        $graph = Graph::decode($json, $projectRoot);

        if (! $graph instanceof Graph) {
            return false;
        }

        if (! Fingerprint::structuralMatches(
            $graph->fingerprint(),
            Fingerprint::compute($projectRoot, ConfigurationFile::fromArguments($arguments), $arguments),
        )) {
            return false;
        }

        $tia = Container::getInstance()->get(Tia::class);
        assert($tia instanceof Tia);

        return ! $tia->replayNeedsCoverage($projectRoot, $arguments);
    }

    /**
     * @param  array<int, string>  $arguments
     */
    private function workerWritesCoverageReport(array $arguments): bool
    {
        return array_any($arguments, fn (string $argument): bool => str_contains($argument, '--coverage-php'));
    }
}
