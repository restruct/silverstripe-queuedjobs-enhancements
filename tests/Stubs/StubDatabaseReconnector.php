<?php

namespace Restruct\QueuedJobsEnhancements\Tests\Stubs;

use Restruct\QueuedJobsEnhancements\Services\DatabaseReconnector;
use SilverStripe\Dev\TestOnly;
use Throwable;

/**
 * DatabaseReconnector for the worker reconnect tests: each reconnect() takes the next entry of
 * $script (a Throwable is thrown, null "reconnects" by restoring the real test connection, see
 * StubLostConnection). Once the script runs out, the last entry repeats.
 */
class StubDatabaseReconnector extends DatabaseReconnector implements TestOnly
{
    /** @var array<int, Throwable|null> */
    public array $script = [null];

    public int $calls = 0;

    public function reconnect(): void
    {
        $next = $this->script[min($this->calls, count($this->script) - 1)] ?? null;
        $this->calls++;
        if ($next instanceof Throwable) {
            throw $next;
        }
        StubLostConnection::restore();
    }
}
