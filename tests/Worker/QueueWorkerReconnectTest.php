<?php

namespace Restruct\QueuedJobsEnhancements\Tests\Worker;

use Monolog\Handler\BufferHandler;
use Monolog\Logger;
use Restruct\QueuedJobsEnhancements\Services\DatabaseReconnector;
use Restruct\QueuedJobsEnhancements\Services\DrainSpawner;
use Restruct\QueuedJobsEnhancements\Tests\Stubs\StubDatabaseReconnector;
use Restruct\QueuedJobsEnhancements\Tests\Stubs\StubDeadDatabase;
use Restruct\QueuedJobsEnhancements\Tests\Stubs\StubLostConnection;
use Restruct\QueuedJobsEnhancements\Tests\Stubs\StubMultiStepJob;
use Restruct\QueuedJobsEnhancements\Tests\Stubs\StubReconnectWorker;
use Restruct\QueuedJobsEnhancements\Tests\Stubs\StubWorkerHooks;
use Restruct\QueuedJobsEnhancements\Worker\QueueWorker;
use RuntimeException;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\Connect\DatabaseException;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * The worker's own reconnect after a lost database connection (#8).
 *
 * The restart is simulated, not real: StubLostConnection swaps the ORM's connection for one whose
 * every query fails with "MySQL server has gone away", and StubDatabaseReconnector "reconnects" by
 * putting the temporary test connection back. A real reconnect cannot run inside a SapphireTest
 * (DB::getConfig() names the main database there, not the temporary one); the real run against a
 * MariaDB that is killed during a job is described in the PR of #8.
 */
class QueueWorkerReconnectTest extends SapphireTest
{
    protected $usesDatabase = true;

    /** @var string[] lines the worker wrote */
    protected array $output = [];

    protected StubDatabaseReconnector $reconnector;

    protected function setUp(): void
    {
        parent::setUp();
        StubWorkerHooks::reset();
        $this->output = [];
        # No time-based parking, and no drain spawn for the jobs queued here
        Config::modify()->set(QueuedJobService::class, 'time_limit', 0);
        Config::modify()->set(DrainSpawner::class, 'enabled', false);
        # Stall handling mails the job admin (EmailService reads both keys from Email's config)
        Config::modify()->set(Email::class, 'queued_job_admin_email', 'jobs-admin@example.com');
        Config::modify()->set(Email::class, 'admin_email', 'site@example.com');
        # Pin the reconnect settings the assertions are written against, whatever a host sets
        Config::modify()->set(QueueWorker::class, 'reconnect_on_connection_lost', true);
        Config::modify()->set(QueueWorker::class, 'reconnect_attempts', 3);
        Config::modify()->set(QueueWorker::class, 'reconnect_wait_seconds', 2);
        Config::modify()->set(QueueWorker::class, 'reconnect_max_wait_seconds', 5);

        $this->reconnector = new StubDatabaseReconnector();
        Injector::inst()->registerService($this->reconnector, DatabaseReconnector::class);
    }

    protected function tearDown(): void
    {
        # Whatever a test did, the temporary database must be back before SapphireTest cleans up
        StubLostConnection::restore();
        StubWorkerHooks::reset();
        parent::tearDown();
    }

    protected function worker(array $options = []): StubReconnectWorker
    {
        return StubReconnectWorker::create(
            array_merge(['queue' => 'queued', 'linger' => 0], $options),
            function (string $message): void {
                $this->output[] = $message;
            }
        );
    }

    protected function queue(QueuedJob $job): int
    {
        return QueuedJobService::singleton()->queueJob($job);
    }

    protected function descriptor(int $id): QueuedJobDescriptor
    {
        # Fresh read, never the get_by_id cache
        return QueuedJobDescriptor::get()->filter('ID', $id)->first();
    }

    /**
     * Kill the connection at step 2 of the job labelled $label: the step's own query fails, and so
     * does every later query of the process, as after a real database restart.
     */
    protected function loseConnectionAt(string $label, int $atStep = 2): void
    {
        StubWorkerHooks::$onStep = function (string $jobLabel, int $step) use ($label, $atStep): void {
            if ($jobLabel === $label && $step === $atStep && !StubLostConnection::isDead()) {
                StubLostConnection::kill();
                throw StubDeadDatabase::goneAway('INSERT INTO "SentMail" ("ID") VALUES (1)');
            }
        };
    }

    /**
     * What the process does at exit: flush whatever the service logger still buffers. A handler
     * left behind by the interrupted run would write its (stale) descriptor now.
     */
    protected function flushServiceLogger(): void
    {
        $logger = QueuedJobService::singleton()->getLogger();
        if ($logger instanceof Logger) {
            foreach ($logger->getHandlers() as $handler) {
                if ($handler instanceof BufferHandler) {
                    $handler->flush();
                }
            }
        }
    }

    public function testRecognisesALostConnection(): void
    {
        $this->assertTrue(DatabaseReconnector::isConnectionLost(StubDeadDatabase::goneAway()));
        $this->assertTrue(DatabaseReconnector::isConnectionLost(
            new DatabaseException('Lost connection to MySQL server during query')
        ));
        # Wrapped by a caller
        $this->assertTrue(DatabaseReconnector::isConnectionLost(
            new RuntimeException('Sync failed', 0, StubDeadDatabase::goneAway())
        ));
        # control: an ordinary error is not a connection problem
        $this->assertFalse(DatabaseReconnector::isConnectionLost(new RuntimeException('Duplicate entry')));
    }

    /**
     * The connection drops during step 2 (which may have sent a mail). The worker reconnects and
     * hands the job to upstream's stall handling, as the health check does for a stalled job: it is
     * restarted (Waiting, ResumeCounts + 1, lock released) and the job admin is mailed. It is not
     * quietly requeued, and the worker does not take the next job in this process.
     */
    public function testJobInterruptedByALostConnectionGoesToStallHandling(): void
    {
        $id = $this->queue(new StubMultiStepJob('mailer', QueuedJob::QUEUED));
        $other = $this->queue(new StubMultiStepJob('other', QueuedJob::QUEUED));
        $this->loseConnectionAt('mailer');

        $worker = $this->worker();
        $exit = $worker->run();

        $this->assertFalse(StubLostConnection::isDead(), 'the worker must have reconnected');
        $this->assertSame(1, $this->reconnector->calls);
        $this->assertSame(['mailer#1', 'mailer#2'], StubWorkerHooks::$ran, 'step 2 ran once, nothing after it');

        $descriptor = $this->descriptor($id);
        $this->assertSame(QueuedJob::STATUS_WAIT, $descriptor->JobStatus, 'restarted by stall handling');
        $this->assertSame(1, (int) $descriptor->ResumeCounts, 'counted as a restart, like a stalled job');
        $this->assertSame(1, (int) $descriptor->StepsProcessed, 'resumes after the last step that was saved');
        $this->assertEmpty($descriptor->Worker, 'lock released');
        $this->assertStringContainsString('connection', (string) $descriptor->SavedJobMessages, 'the job log says why');
        $this->assertEmailSent('jobs-admin@example.com', null, '/Stalled job/');

        $this->assertSame(QueuedJob::STATUS_NEW, $this->descriptor($other)->JobStatus, 'the next job waits');
        $this->assertSame(QueueWorker::EXIT_MORE_WORK, $exit, 'a fresh runner resumes the job');
        $out = implode("\n", $this->output);
        $this->assertStringContainsString('database connection lost', $out);
        $this->assertStringContainsString('stall handling', $out);

        # The interrupted run's log handler must not write its stale (Broken) descriptor later on
        $this->flushServiceLogger();
        $this->assertSame(QueuedJob::STATUS_WAIT, $this->descriptor($id)->JobStatus);
    }

    /**
     * A job that has used up its restarts is paused by stall handling, exactly as a stalled one.
     */
    public function testJobThatUsedItsRestartsIsPaused(): void
    {
        $id = $this->queue(new StubMultiStepJob('mailer', QueuedJob::QUEUED));
        $descriptor = $this->descriptor($id);
        $descriptor->ResumeCounts = (int) Config::inst()->get(QueuedJobService::class, 'stall_threshold');
        $descriptor->write();
        $this->loseConnectionAt('mailer');

        $this->worker()->run();

        $this->assertSame(QueuedJob::STATUS_PAUSED, $this->descriptor($id)->JobStatus);
        $this->assertSame(['mailer#1', 'mailer#2'], StubWorkerHooks::$ran);
    }

    /**
     * The connection is gone before the worker looks for a job (dropped between two jobs): it
     * reconnects and carries on.
     */
    public function testConnectionLostBetweenJobsIsRestored(): void
    {
        $id = $this->queue(new StubMultiStepJob('later', QueuedJob::QUEUED));
        StubLostConnection::kill();

        $exit = $this->worker()->run();

        $this->assertSame(0, $exit);
        $this->assertSame(1, $this->reconnector->calls);
        $this->assertSame(QueuedJob::STATUS_COMPLETE, $this->descriptor($id)->JobStatus);
    }

    /**
     * The server is still starting: the reconnect is retried with a doubling wait, capped.
     */
    public function testReconnectRetriesWithBackoff(): void
    {
        $id = $this->queue(new StubMultiStepJob('later', QueuedJob::QUEUED));
        StubLostConnection::kill();
        $this->reconnector->script = [
            new DatabaseException('No such file or directory'),
            new DatabaseException('No such file or directory'),
            null,
        ];

        $worker = $this->worker();
        $worker->run();

        $this->assertSame(3, $this->reconnector->calls);
        $this->assertSame([2.0, 4.0, 5.0], $worker->waits, 'waits double from reconnect_wait_seconds, capped');
        $this->assertSame(QueuedJob::STATUS_COMPLETE, $this->descriptor($id)->JobStatus);
    }

    /**
     * The retry budget runs out: the worker stops with a clear message and a failure exit code,
     * instead of dying on an uncaught exception. The interrupted job stays for upstream's stall
     * detection.
     */
    public function testWorkerStopsWhenTheRetryBudgetRunsOut(): void
    {
        $id = $this->queue(new StubMultiStepJob('mailer', QueuedJob::QUEUED));
        $this->loseConnectionAt('mailer');
        $this->reconnector->script = [new DatabaseException('No such file or directory')];

        $worker = $this->worker();
        $exit = $worker->run();

        $this->assertSame(3, $this->reconnector->calls, 'reconnect_attempts');
        $this->assertSame(QueueWorker::EXIT_DATABASE_GONE, $exit);
        $this->assertNotSame(0, $exit);
        $this->assertNotSame(QueueWorker::EXIT_MORE_WORK, $exit);
        $this->assertStringContainsString('could not reconnect', implode("\n", $this->output));

        StubLostConnection::restore();
        $this->assertSame(QueuedJob::STATUS_RUN, $this->descriptor($id)->JobStatus, 'left for stall detection');
    }

    /**
     * Switched off: the worker behaves as before 1.11.0, and never reconnects.
     */
    public function testCanBeSwitchedOff(): void
    {
        Config::modify()->set(QueueWorker::class, 'reconnect_on_connection_lost', false);
        $this->queue(new StubMultiStepJob('later', QueuedJob::QUEUED));
        StubLostConnection::kill();

        try {
            $this->worker()->run();
            $this->fail('the lost connection should end the run');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('gone away', $e->getMessage());
        }
        $this->assertSame(0, $this->reconnector->calls);
    }
}
