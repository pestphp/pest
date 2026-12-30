<?php

declare(strict_types=1);

namespace Pest\Subscribers;

use Pest\Plugins\Tia\Recorder;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;

/**
 * @internal
 */
final readonly class EnsureTiaRecordsWithCoverage implements ExecutionStartedSubscriber
{
    public function __construct(private Recorder $recorder) {}

    public function notify(ExecutionStarted $event): void
    {
        $this->recorder->recordWithCoverage();
    }
}
