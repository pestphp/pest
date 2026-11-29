<?php

declare(strict_types=1);

namespace Pest\Subscribers;

use Pest\Plugins\Tia\Recorder;
use PHPUnit\Event\TestRunner\Configured;
use PHPUnit\Event\TestRunner\ConfiguredSubscriber;

/**
 * @internal
 */
final readonly class EnsureTiaCoverageIsFiltered implements ConfiguredSubscriber
{
    public function __construct(private Recorder $recorder) {}

    public function notify(Configured $event): void
    {
        $this->recorder->restrictCoverageToSourceScope();
    }
}
