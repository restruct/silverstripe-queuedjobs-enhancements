<?php

namespace Restruct\QueuedJobsEnhancements\Tests\Stubs;

/**
 * The signal-less worker with its reconnect waits recorded instead of slept.
 */
class StubReconnectWorker extends StubSignallessQueueWorker
{
    /** @var float[] */
    public array $waits = [];

    protected function sleepSeconds(float $seconds): void
    {
        $this->waits[] = $seconds;
    }
}
