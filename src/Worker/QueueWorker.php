<?php

namespace Restruct\QueuedJobsEnhancements\Worker;

use InvalidArgumentException;
use Monolog\Handler\BufferHandler;
use Monolog\Logger;
use ReflectionProperty;
use Restruct\QueuedJobsEnhancements\Services\DatabaseReconnector;
use Restruct\QueuedJobsEnhancements\Services\DrainSpawner;
use Restruct\QueuedJobsEnhancements\Services\ImmediateJobRunner;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Resettable;
use SilverStripe\i18n\i18n;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Security;
use SilverStripe\Subsites\Model\Subsite;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobHandler;
use Symbiote\QueuedJobs\Services\QueuedJobService;
use Throwable;

/**
 * A one-shot draining queue runner, modelled on Laravel's `queue:work --stop-when-empty`: it runs
 * the due jobs of the given queue(s) in series and exits when they are empty (after a short linger,
 * see $linger). It is the drain runner that bin/qje-drain.sh starts for the immediate queue (see
 * DrainSpawner). Since 1.7.0 this is its only mode: the resident (long-running, polling) worker
 * mode of 1.6.0, its --sleep option and its restart signal (queuedjobs:restart /
 * QueuedJobsRestartTask, WorkerRestartSignal) were removed, and so was the single-job --job mode
 * that ImmediateJobRunner's per-job spawn used up to 1.6.0.
 *
 * Each pass takes ONE job via upstream's own QueuedJobService::getNextPendingJob() and runs it
 * through QueuedJobService::runJob(), which takes the per-descriptor mutex (grabMutex()), handles
 * RunAs, nests config and parks the job when memory or time runs out. That is exactly the body of
 * QueuedJobService::processJobQueue()'s loop; the worker runs it one job at a time instead of
 * draining the queue in one call, because the checks Laravel makes between jobs (max jobs, SIGTERM,
 * memory) need a point between two jobs to run at. Job selection is not
 * reimplemented here.
 *
 * Version-neutral: the Silverstripe 5 task (QueuedJobsWorkTask) and the Silverstripe 6 sake command
 * (QueueWorkCommand) only parse their options into the array the constructor takes, and hand in a
 * function to write output lines with.
 *
 * The exit code tells the wrapper whether to start another runner: 0 when there is nothing left for
 * this runner (queue empty after the linger, queue paused, or it stopped before running any job),
 * EXIT_MORE_WORK when it stopped early after running jobs, with work possibly left (max-jobs,
 * max-time, memory, or a job parked as Waiting). A stop signal (SIGTERM/SIGINT/SIGQUIT) exits 0:
 * the runner was asked to go away.
 *
 * After each job it ran, the runner deletes upstream's trigger file `queuedjob-<ID>` of that job
 * (see deleteTriggerFile()).
 *
 * The `requested` mode runs the start requests of DrainSpawner::requestStart() instead of a queue:
 * only the descriptors that have a request file in DrainSpawner::startRequestFolder(), whatever
 * their queue, oldest ID first, while they are New (and due) or Waiting (parked by a previous
 * runner). A request is deleted once its job ran (unless the job was parked again), and so is a
 * stale one: no such descriptor, a job that is already running, finished or not due. The `queue`
 * option is not used in that mode. The exit codes are the same.
 *
 * Health checks and default jobs are NOT run here: they belong to ProcessJobQueueTask's runQueue(),
 * which the existing cron keeps calling. The worker is an addition to that cron, not a replacement.
 *
 * A lost database connection (a database restart: "MySQL server has gone away" / "Lost connection
 * to MySQL server") does not end the worker, since 1.11.0 (#8): it reconnects within a retry
 * budget (see $reconnect_attempts), and a job the restart interrupted is handed to upstream's stall
 * handling (see handOverToStallHandling()) rather than left Running and locked until the health
 * check finds it. If the database does not come back within the budget, the worker stops with
 * EXIT_DATABASE_GONE.
 *
 * @config int|float $linger
 * @config bool $reconnect_on_connection_lost
 * @config int $reconnect_attempts
 * @config int|float $reconnect_wait_seconds
 * @config int|float $reconnect_max_wait_seconds
 * @config bool $reset_resettables_between_jobs
 * @config array $resettables_skip
 */
class QueueWorker
{
    use Configurable;
    use Injectable;

    /**
     * Exit code of a one-shot run that stopped early with work possibly left: sysexits' EX_TEMPFAIL.
     * bin/qje-drain.sh starts a new runner when it sees it.
     */
    public const EXIT_MORE_WORK = 75;

    /**
     * Exit code when the database connection was lost and did not come back within the retry budget
     * (see $reconnect_attempts): sysexits' EX_UNAVAILABLE. Not 0 or EXIT_MORE_WORK, so
     * bin/qje-drain.sh treats it as a failed run.
     */
    public const EXIT_DATABASE_GONE = 69;

    /**
     * Seconds between two looks at the queue while lingering (see $linger).
     */
    public const LINGER_INTERVAL = 0.5;

    /**
     * After the queue is found empty, keep looking for a new due job every
     * LINGER_INTERVAL seconds for this many seconds before exiting. A job dispatched while the runner
     * is about to exit is then run by this process instead of costing a new boot. 0 disables it.
     * The `linger` option of the task/command overrides this.
     */
    private static $linger = 2;

    /**
     * Between two jobs, call reset() on every SilverStripe\Core\Resettable implementor, as
     * FlushableTestState does between two tests, so an in-memory cache that one job filled cannot
     * reach the next job in the same process. Off by default in 1.x (#11): no field failure has been
     * seen, some reset() implementations are costly (DataObject::reset() drops the schema and
     * table caches), and code may rely on state carried over between jobs. See resettables_skip.
     */
    private static $reset_resettables_between_jobs = false;

    /**
     * Resettable classes that reset_resettables_between_jobs leaves alone. Either form works:
     * a list entry (`- My\Service`) skips the class, and a keyed entry (`My\Service: true|false`)
     * skips it or, with false, takes it off the list again. Config arrays merge, so the keyed false
     * form is how a project resets a class that is skipped here by default.
     *
     * Versioned is skipped by default: the runner already puts the reading mode back after each job
     * (runOneJob()), and Versioned::reset() would then clear it to '' and read the session of the
     * current controller, which a Silverstripe 6 sake command does not have (an Error on every job).
     */
    private static $resettables_skip = [
        'SilverStripe\Versioned\Versioned' => true,
    ];

    /**
     * Reconnect after a lost database connection instead of dying on it (#8). On by default since
     * 1.11.0. With false, a lost connection ends the run as before: the exception escapes, and the
     * interrupted job stays Running and locked until upstream's health check restarts it.
     */
    private static $reconnect_on_connection_lost = true;

    /**
     * How many times to try reconnecting after a lost connection before giving up (the retry
     * budget). The server is often still starting at the first attempt.
     */
    private static $reconnect_attempts = 6;

    /**
     * Seconds to wait before the first reconnect attempt; doubled before every next one, up to
     * $reconnect_max_wait_seconds. With the defaults the waits are 2, 4, 8, 16, 32 and 60 seconds,
     * about two minutes in all. Each attempt can take longer than its wait: with
     * restruct/silverstripe-admintweaks installed, its RetryingMySQLiConnector retries every
     * connect() for up to retry_budget_cli seconds of its own.
     */
    private static $reconnect_wait_seconds = 2;

    /**
     * Upper limit, in seconds, of a single wait between two reconnect attempts.
     */
    private static $reconnect_max_wait_seconds = 60;

    /**
     * Option defaults. Names follow Laravel's `queue:work`.
     */
    public const DEFAULTS = [
        # comma list, highest priority first
        'queue' => 'immediate',
        # seconds; 0 = no limit
        'max-time' => 3600,
        # 0 = no limit
        'max-jobs' => 0,
        # null = the QueuedJobService memory_limit (or PHP's memory_limit when that is unset)
        'memory' => null,
        # seconds to keep looking for new jobs before exiting when the queue is empty.
        # null = the $linger config (default 2); 0 = exit at once
        'linger' => null,
        # run the start requests (DrainSpawner::requestStart()) instead of the queue(s)
        'requested' => false,
    ];

    /** @var string[] queue type constants (QueuedJob::IMMEDIATE etc), in priority order */
    protected array $queues = [];

    protected int $maxTime = 0;

    protected int $maxJobs = 0;

    /** @var int bytes; 0 = no limit */
    protected int $memoryLimit = 0;

    /** @var float seconds; see $linger */
    protected float $lingerSeconds = 0;

    /** @var bool the `requested` mode (see the class doc) */
    protected bool $requested = false;

    /** @var callable function (string $message): void */
    protected $write;

    /** @var int unix timestamp the worker started at */
    protected int $startedAt = 0;

    protected int $jobsRun = 0;

    /** @var string|null set by handleSignal(); the worker exits at the next point between jobs */
    protected ?string $signalReason = null;

    /** @var bool set when a lost database connection did not come back within the retry budget */
    protected bool $databaseGone = false;

    /** @var int|null the job that runOneJob() last handed to stall handling after a lost connection */
    protected ?int $handedOverJobId = null;

    /**
     * @param array $options see DEFAULTS; unknown keys (such as the removed sleep, job and
     *   stop-when-empty) are ignored
     * @param callable|null $write function (string $message): void
     */
    public function __construct(array $options = [], ?callable $write = null)
    {
        $options = array_merge(static::DEFAULTS, array_filter($options, fn ($value) => $value !== null));

        $this->queues = static::parseQueues((string) $options['queue']);
        $this->maxTime = max(0, (int) $options['max-time']);
        $this->maxJobs = max(0, (int) $options['max-jobs']);
        $this->memoryLimit = $options['memory'] !== null && $options['memory'] !== ''
            ? static::parseMemory((string) $options['memory'])
            : static::serviceMemoryLimit();
        $linger = $options['linger'] !== null && $options['linger'] !== ''
            ? $options['linger']
            : static::config()->get('linger');
        $this->lingerSeconds = max(0.0, (float) $linger);
        # A flag from the SS6 command (bool) or the SS5 task (a string such as '1')
        $this->requested = static::isTruthy($options['requested']);
        $this->write = $write ?: function (string $message): void {
            echo $message . PHP_EOL;
        };
    }

    /**
     * Run until the queues are empty (after the linger), a limit is reached or a stop signal
     * arrives. Returns a process exit code (see the class doc).
     *
     * Entry points must not touch QueuedJobService before calling this (see disableShutdownDrain());
     * anything they need to do with the service, such as adding a log handler, goes in $onServiceReady.
     *
     * @param callable|null $onServiceReady function (QueuedJobService $service): void
     */
    public function run(?callable $onServiceReady = null): int
    {
        # MUST come before the first QueuedJobService::singleton() of this process: see the method
        $this->disableShutdownDrain();

        $service = QueuedJobService::singleton();
        if ($onServiceReady) {
            $onServiceReady($service);
        }
        $this->startedAt = DBDatetime::now()->getTimestamp();
        $this->registerSignalHandlers();

        $this->output(sprintf(
            'Worker started (pid %d) on %s',
            getmypid(),
            $this->requested
                ? 'requested jobs'
                : 'queue(s) ' . implode(',', array_map([static::class, 'queueName'], $this->queues))
        ));

        # Microtime, not DBDatetime: a mocked "now" in tests would never move on and linger forever
        $lingerUntil = null;

        while (true) {
            # A lost database connection between jobs (looking for the next job, reading a status)
            # is restored here; one during a job is handled in runOneJob()
            try {
                $reason = $this->stopReason();
                if ($reason !== null) {
                    $this->output(sprintf('Worker stopping after %d job(s): %s', $this->jobsRun, $reason));
                    return $this->earlyStopExitCode();
                }

                # Paused queue: start nothing. Nothing can be run, which is the same as an empty queue;
                # the jobs stay queued for the next dispatch or the cron once the queue is unpaused.
                if ($service->isMaintenanceLockActive()) {
                    $this->output(sprintf('Worker stopping after %d job(s): queue paused (maintenance lock)', $this->jobsRun));
                    return 0;
                }

                $descriptor = $this->nextJob($service);
                if (!$descriptor) {
                    # Linger: a job queued just after the empty check above would otherwise wait
                    # for a new runner (a full boot), or be missed if its dispatch found this
                    # runner's lock still held. Short sleeps, so a due job starts within
                    # LINGER_INTERVAL. stopReason() is checked at the top of every pass, so a
                    # signal or max-time still ends the linger.
                    $now = microtime(true);
                    if ($lingerUntil === null) {
                        $lingerUntil = $now + $this->lingerSeconds;
                    }
                    if ($now < $lingerUntil) {
                        usleep((int) round(min(static::LINGER_INTERVAL, $lingerUntil - $now) * 1000000));
                        continue;
                    }
                    $this->output(sprintf('Worker stopping after %d job(s): queue empty', $this->jobsRun));
                    return 0;
                }
                # Found work: the next empty queue starts a fresh linger
                $lingerUntil = null;

                $this->runOneJob($service, (int) $descriptor->ID);

                # The connection dropped during the job and did not come back: nothing more can be
                # done in this process, not even settling the request (see runOneJob())
                if ($this->databaseGone) {
                    return $this->databaseGoneExitCode();
                }

                if ($this->requested) {
                    $this->settleRequest((int) $descriptor->ID);
                }

                # Handed to stall handling after a lost connection (see runOneJob()). Restarted, it is
                # Waiting now; like a job parked for memory it is resumed by a fresh runner, which
                # also starts on a fresh connection and fresh in-memory state
                if ($this->handedOverJobId === (int) $descriptor->ID) {
                    $this->output(sprintf(
                        'Worker stopping after %d job(s): job #%d was handed to stall handling after a lost database connection',
                        $this->jobsRun,
                        $descriptor->ID
                    ));
                    return $this->earlyStopExitCode();
                }

                # A job left Waiting was parked by runJob() because memory or time ran out (or because
                # we asked it to stop after its step). It needs a fresh process to continue, so this
                # runner exits; on EXIT_MORE_WORK the drain wrapper starts a new one, which resumes the
                # job first (getNextPendingJob() returns Waiting jobs before New ones).
                if ($this->isWaiting((int) $descriptor->ID)) {
                    $this->output(sprintf(
                        'Worker stopping after %d job(s): job #%d was left Waiting (memory/time limit or stop signal)',
                        $this->jobsRun,
                        $descriptor->ID
                    ));
                    return $this->earlyStopExitCode();
                }
            } catch (Throwable $e) {
                if (!$this->reconnectsOnConnectionLost() || !DatabaseReconnector::isConnectionLost($e)) {
                    throw $e;
                }
                $this->output(sprintf('Worker: database connection lost between jobs (%s)', static::errorLine($e)));
                if (!$this->restoreConnection()) {
                    return $this->databaseGoneExitCode();
                }
            }
        }
    }

    /**
     * Exit code for a stop with work possibly left (a limit or a parked job; a stop signal always
     * exits 0). EXIT_MORE_WORK only when this run got some work done: a
     * runner that stops before its first job (e.g. a memory limit already passed at boot) would stop
     * the same way every time, and the drain wrapper would start runners in a tight loop. Its jobs
     * stay queued for the next dispatch or the cron.
     */
    protected function earlyStopExitCode(): int
    {
        # A stop signal means someone wants this runner gone (a deploy, a manual stop, Supervisor).
        # EXIT_MORE_WORK would make the drain wrapper start a new runner at once, possibly from an
        # old release's paths. A job the signal left Waiting is run by the next dispatch or the cron.
        if ($this->signalReason !== null) {
            return 0;
        }
        if ($this->jobsRun > 0) {
            return static::EXIT_MORE_WORK;
        }

        return 0;
    }

    /**
     * Next job over the queues in priority order, using upstream's own selection.
     */
    protected function nextJob(QueuedJobService $service): ?QueuedJobDescriptor
    {
        if ($this->requested) {
            return $this->nextRequestedJob();
        }

        foreach ($this->queues as $queue) {
            $descriptor = $service->getNextPendingJob($queue);
            if ($descriptor) {
                return $descriptor;
            }
        }

        return null;
    }

    /**
     * The next requested descriptor that can run (see the class doc), oldest ID first. Stale requests
     * found on the way are deleted. Not upstream's getNextPendingJob(): that one picks the next job of
     * a whole queue, and this mode must run only the jobs that asked.
     */
    protected function nextRequestedJob(): ?QueuedJobDescriptor
    {
        foreach ($this->requestedIds() as $id) {
            # Fresh read, never the get_by_id cache: another process may have started the job
            $descriptor = QueuedJobDescriptor::get()->filter('ID', $id)->first();
            if (!$descriptor) {
                # Deleted, or never committed (a rolled-back transaction)
                $this->deleteRequest($id);
                continue;
            }
            if ($descriptor->JobStatus === QueuedJob::STATUS_WAIT) {
                # Parked by a previous runner (memory, time, a stop signal): resume it
                return $descriptor;
            }
            if ($descriptor->JobStatus === QueuedJob::STATUS_NEW && DrainSpawner::isDue($descriptor->StartAfter)) {
                return $descriptor;
            }
            # Running or Initialising (the cron or another runner has it), finished, broken, paused,
            # or New with a StartAfter moved into the future: its queue's cron owns it now
            $this->deleteRequest($id);
        }

        return null;
    }

    /**
     * After a requested job ran: drop its request unless runJob() parked it as Waiting (the next
     * runner resumes it, see run()). Also dropped when the job is still New, which means runJob() did
     * not get its mutex (another process had just taken it); keeping that request would make this
     * runner pick the same job again and again.
     */
    protected function settleRequest(int $jobId): void
    {
        if (!$this->isWaiting($jobId)) {
            $this->deleteRequest($jobId);
        }
    }

    /**
     * IDs of the start request files, ascending. Anything in the folder that is not a plain number
     * is ignored (and left alone).
     *
     * @return int[]
     */
    protected function requestedIds(): array
    {
        $folder = DrainSpawner::singleton()->startRequestFolder();
        $ids = [];
        foreach ((array) @scandir($folder) as $name) {
            if (is_string($name) && ctype_digit($name) && (int) $name > 0) {
                $ids[] = (int) $name;
            }
        }
        sort($ids);

        return $ids;
    }

    protected function deleteRequest(int $jobId): void
    {
        @unlink(DrainSpawner::singleton()->startRequestFolder() . '/' . $jobId);
    }

    /**
     * Run one job through runJob(), with the state a job may change put back afterwards.
     */
    protected function runOneJob(QueuedJobService $service, int $jobId): void
    {
        # Same as processJobQueue(): clear the subsite so a previous job's subsite cannot leak
        if (class_exists(Subsite::class)) {
            Subsite::changeSubsite(0);
        }

        $originalUser = Security::getCurrentUser();

        # runJob() already nests Config and switches/restores the RunAs user. It does not restore
        # the Versioned reading mode or the locale, which a job may well change, and in a
        # long-lived process that change would carry into every later job.
        $run = function () use ($service, $jobId) {
            return $service->runJob($jobId);
        };
        if (class_exists(Versioned::class)) {
            $inner = $run;
            $run = function () use ($inner) {
                return Versioned::withVersionedMode($inner);
            };
        }

        try {
            i18n::with_locale(i18n::get_locale(), $run);
        } catch (Throwable $e) {
            if ($this->reconnectsOnConnectionLost() && DatabaseReconnector::isConnectionLost($e)) {
                # The database went away during the job. runJob() caught the job's error, then
                # failed to write the descriptor, and so did handleBrokenJobException(): the
                # descriptor is still Running and locked in the database (#8)
                $this->recoverInterruptedJob($service, $jobId, $e);
            } else {
                # runJob() catches what a job throws; this is what is left (e.g. a descriptor deleted
                # under us). Log it and carry on with the next job rather than kill the worker.
                $this->output(sprintf('Job #%d failed to run: %s', $jobId, $e->getMessage()));
            }
        }

        # Whatever the outcome (complete, broken, or parked Waiting), see the method
        $this->deleteTriggerFile($jobId);

        $this->jobsRun++;
        $this->resetState($originalUser);
    }

    /**
     * A job's run ended on a lost database connection: drop what the interrupted run left behind,
     * reconnect within the retry budget, and hand the job to stall handling. Sets $databaseGone
     * when the connection does not come back (the job then stays Running and locked, and
     * upstream's health check restarts it once the database is back), else $handedOverJobId.
     */
    protected function recoverInterruptedJob(QueuedJobService $service, int $jobId, Throwable $e): void
    {
        $this->output(sprintf('Job #%d: database connection lost (%s)', $jobId, static::errorLine($e)));

        # First, whatever happens next: the interrupted run's log buffer holds its own copy of the
        # descriptor, already marked Broken in memory, and would write it at the next flush or at
        # process exit, over whatever stall handling decides
        $this->dropInterruptedRunLogHandlers($service);

        if (!$this->restoreConnection()) {
            $this->databaseGone = true;
            return;
        }

        $this->handOverToStallHandling($service, $jobId, $e);
    }

    /**
     * Give a job that a lost connection interrupted to upstream's stall handling, exactly as the
     * health check does for a stalled job (QueuedJobService::restartStalledJob(), protected, called
     * on the service itself so a project's own service subclass is honoured): the lock is released
     * and, while ResumeCounts is below stall_threshold, the job is restarted (Waiting, ResumeCounts
     * + 1), otherwise paused; either way it is logged and the job admin is mailed. On Silverstripe 6
     * a paused job can then be retried automatically, as upstream configures it.
     *
     * Not a quiet requeue, on purpose: the step that was running when the connection dropped may
     * have done something outside the database already (sent a mail, called an API), and runs
     * again on restart. The restart is counted and reported, and a job that keeps being interrupted
     * ends up Paused instead of repeating that step without end. The health check would do the
     * same, only up to an hour later.
     *
     * Only a job that is still Running or Initialising (what the health check looks at) is handed
     * over. Anything else, such as a job that the connection loss caught before it was started
     * (still New), is left as it is.
     */
    protected function handOverToStallHandling(QueuedJobService $service, int $jobId, Throwable $e): void
    {
        try {
            # Fresh read, never the get_by_id cache
            $descriptor = QueuedJobDescriptor::get()->filter('ID', $jobId)->first();
            $status = $descriptor ? (string) $descriptor->JobStatus : null;
            if (!in_array($status, [QueuedJob::STATUS_RUN, QueuedJob::STATUS_INIT], true)) {
                $this->output(sprintf(
                    'Job #%d is %s after the reconnect, left as it is',
                    $jobId,
                    $status ?? 'gone'
                ));
                return;
            }

            # Say on the job itself why it was restarted; restartStalledJob() writes the descriptor.
            # The same line format as AbstractQueuedJob::addMessage().
            $messages = @unserialize((string) $descriptor->SavedJobMessages);
            $messages = is_array($messages) ? $messages : [];
            $messages[] = '[' . DBDatetime::now()->Rfc2822() . '][WARNING] '
                . sprintf(
                    'The database connection was lost during this job (%s). The queue runner reconnected '
                    . 'and handed the job to stall handling; the step that was running may run again.',
                    static::errorLine($e)
                );
            $descriptor->SavedJobMessages = serialize($messages);

            (function (QueuedJobDescriptor $stalled): void {
                /** @var QueuedJobService $this */
                $this->restartStalledJob($stalled);
            })->call($service, $descriptor);

            $this->handedOverJobId = $jobId;
            $this->output(sprintf(
                'Job #%d handed to stall handling after the reconnect: now %s (resume count %d, stall_threshold %d)',
                $jobId,
                $descriptor->JobStatus,
                (int) $descriptor->ResumeCounts,
                (int) Config::inst()->get(QueuedJobService::class, 'stall_threshold')
            ));
        } catch (Throwable $handOverError) {
            # e.g. the connection dropped again: the job stays Running and locked, and the health
            # check restarts it later. The worker goes on; its own loop notices a dead connection.
            $this->output(sprintf(
                'Job #%d could not be handed to stall handling: %s',
                $jobId,
                static::errorLine($handOverError)
            ));
        }
    }

    /**
     * Take the buffered log handlers that QueuedJobService::runJob() added for the job off the
     * service logger. runJob() normally does that in finaliseLogging(), which the lost connection
     * skipped. The job's own buffer (around QueuedJobHandler, which writes the descriptor it holds)
     * is discarded, not flushed: that descriptor copy is stale. Its buffer also registered a
     * shutdown flush, which an empty buffer makes harmless. Any other buffered handler is flushed
     * and removed, as finaliseLogging() does.
     */
    protected function dropInterruptedRunLogHandlers(QueuedJobService $service): void
    {
        try {
            $logger = $service->getLogger();
            if (!$logger instanceof Logger) {
                return;
            }
            $kept = [];
            foreach ($logger->getHandlers() as $handler) {
                if (!$handler instanceof BufferHandler) {
                    $kept[] = $handler;
                    continue;
                }
                if (static::wrapsJobHandler($handler)) {
                    $handler->clear();
                } else {
                    try {
                        $handler->flush();
                    } catch (Throwable $flushError) {
                        # A handler that needs the database cannot write now; its lines are lost
                        $handler->clear();
                    }
                }
            }
            $logger->setHandlers($kept);
        } catch (Throwable $loggerError) {
            $this->output('Could not clean up the job log handlers: ' . static::errorLine($loggerError));
        }
    }

    /**
     * Does this BufferHandler wrap upstream's QueuedJobHandler (the per-job descriptor log)?
     * Monolog has no getter for the wrapped handler, so read the property. If that ever fails,
     * treat it as a job handler: discarding a few log lines is better than a stale write.
     */
    protected static function wrapsJobHandler(BufferHandler $handler): bool
    {
        try {
            # No setAccessible(): reflection reads protected properties since PHP 8.1 (the module's
            # floor), and the call is deprecated in PHP 8.5
            $property = new ReflectionProperty(BufferHandler::class, 'handler');

            return $property->getValue($handler) instanceof QueuedJobHandler;
        } catch (Throwable $e) {
            return true;
        }
    }

    /**
     * Reconnect within the retry budget: up to reconnect_attempts tries, each after a wait that
     * starts at reconnect_wait_seconds and doubles, capped at reconnect_max_wait_seconds. True when
     * the connection is back.
     */
    protected function restoreConnection(): bool
    {
        $attempts = max(1, (int) static::config()->get('reconnect_attempts'));
        # A floor of 0.05 s, so a zero cannot turn the retries into a busy loop against a server
        # that is starting up
        $wait = max(0.05, (float) static::config()->get('reconnect_wait_seconds'));
        $maxWait = max($wait, (float) static::config()->get('reconnect_max_wait_seconds'));
        $reconnector = Injector::inst()->get(DatabaseReconnector::class);

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $this->sleepSeconds($wait);
            try {
                $reconnector->reconnect();
                $this->output(sprintf('Database reconnected (attempt %d of %d)', $attempt, $attempts));
                return true;
            } catch (Throwable $e) {
                $this->output(sprintf(
                    'Database reconnect attempt %d of %d failed: %s',
                    $attempt,
                    $attempts,
                    static::errorLine($e)
                ));
            }
            $wait = min($wait * 2, $maxWait);
        }

        return false;
    }

    /**
     * Exit code and message for a connection that did not come back within the budget.
     */
    protected function databaseGoneExitCode(): int
    {
        $this->output(sprintf(
            'Worker stopping after %d job(s): could not reconnect to the database within %d attempt(s). '
            . 'A job it interrupted stays Running until the health check restarts it.',
            $this->jobsRun,
            max(1, (int) static::config()->get('reconnect_attempts'))
        ));

        return static::EXIT_DATABASE_GONE;
    }

    protected function reconnectsOnConnectionLost(): bool
    {
        return (bool) static::config()->get('reconnect_on_connection_lost');
    }

    /**
     * A wait between two reconnect attempts. A method of its own so a test can record it instead.
     */
    protected function sleepSeconds(float $seconds): void
    {
        usleep((int) round($seconds * 1000000));
    }

    /**
     * The last line of an exception message that has text: a DatabaseException puts the query first
     * and the server's error last, and the error is what an output line needs.
     */
    protected static function errorLine(Throwable $e): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $e->getMessage()))));

        return $lines ? end($lines) : get_class($e);
    }

    /**
     * Delete upstream's trigger file `<getJobDir()>/queuedjob-<ID>` of a job this runner has run.
     *
     * QueuedJobDescriptor::activateOnQueue() writes it for every IMMEDIATE job while
     * QueuedJobService.use_shutdown_function is false, for an inotify watcher to react to, and
     * upstream only deletes it when the job completes (cleanupJob()). The drain spawn does not need
     * the file, and a broken job's file would stay behind for good (a parked one's until the job
     * completes). So it is deleted after every run, whatever the outcome: a job parked as Waiting is
     * found again in the DATABASE by the next runner (getNextPendingJob()), never through its file.
     * Files of jobs this runner did not run are left alone.
     *
     * Quiet: a missing file is normal (with use_shutdown_function true none is written), and a
     * failure here must never stop the runner.
     */
    protected function deleteTriggerFile(int $jobId): void
    {
        try {
            @unlink(ImmediateJobRunner::triggerFolder() . '/queuedjob-' . $jobId);
        } catch (Throwable $e) {
            # e.g. the job folder cannot be created; the file, if any, is harmless
        }
    }

    /**
     * Put back per-request state between jobs. What runJob() already does is not repeated here.
     */
    protected function resetState($originalUser): void
    {
        # A job may log a member in; the next job must not inherit them
        if (Security::getCurrentUser() !== $originalUser) {
            Security::setCurrentUser($originalUser);
        }

        # Drop the DataObject get_one/get_by_id cache. Besides memory, this matters for
        # correctness: on Silverstripe 5 runJob() reads the descriptor through
        # DataObject::get_by_id(), which caches, so a descriptor read by an earlier job would be
        # served stale to a later one in the same process.
        DataObject::flush_and_destroy_cache();

        # Opt-in (#11): what FlushableTestState does between tests. After the cache flush above,
        # which stays as it is whether this is on or not.
        if (static::config()->get('reset_resettables_between_jobs')) {
            $this->resetResettables();
        }

        gc_collect_cycles();
    }

    /**
     * Call reset() on every Resettable that is not in resettables_skip. One implementor that throws
     * is reported through the runner's output and does not stop the runner or skip the rest: a
     * reset() written for the test state may assume a web request (a current controller, a session)
     * that a CLI runner does not have.
     */
    protected function resetResettables(): void
    {
        $skip = static::skippedResettables();
        foreach ($this->resettableClasses() as $class) {
            # Manifest class names keep their case; the skip list is compared case-insensitively,
            # as PHP class names are
            if (isset($skip[strtolower($class)])) {
                continue;
            }
            try {
                $class::reset();
            } catch (Throwable $e) {
                $this->output(sprintf(
                    'Resettable %s::reset() failed between jobs: %s',
                    $class,
                    $e->getMessage()
                ));
            }
        }
    }

    /**
     * The Resettable implementors to reset, in manifest order. A method of its own so a test can
     * control the order.
     *
     * @return string[] class names
     */
    protected function resettableClasses(): array
    {
        return array_values(ClassInfo::implementorsOf(Resettable::class));
    }

    /**
     * resettables_skip as a set of lower-cased class names (see its doc for the two forms).
     *
     * @return array<string, true>
     */
    protected static function skippedResettables(): array
    {
        $skip = [];
        $unskip = [];
        foreach ((array) static::config()->get('resettables_skip') as $key => $value) {
            if (is_int($key)) {
                # List form: the value is the class
                if (is_string($value) && $value !== '') {
                    $skip[strtolower($value)] = true;
                }
            } elseif ($value) {
                # Keyed form, true: skip
                $skip[strtolower($key)] = true;
            } else {
                # Keyed form, false: reset after all, whatever order the merged config has
                $unskip[strtolower($key)] = true;
            }
        }

        return array_diff_key($skip, $unskip);
    }

    /**
     * Why the worker should stop now, or null to carry on. Checked between jobs and while lingering.
     */
    protected function stopReason(): ?string
    {
        if ($this->signalReason !== null) {
            return $this->signalReason;
        }
        if ($this->maxJobs > 0 && $this->jobsRun >= $this->maxJobs) {
            return sprintf('max-jobs (%d) reached', $this->maxJobs);
        }
        if ($this->maxTime > 0 && DBDatetime::now()->getTimestamp() - $this->startedAt >= $this->maxTime) {
            return sprintf('max-time (%ds) reached', $this->maxTime);
        }
        # Peak, not current, usage: that is what QueuedJobService::isMemoryTooHigh() compares, so
        # once the peak is over the service limit every later job would be parked after one step.
        if ($this->memoryLimit > 0 && memory_get_peak_usage(false) >= $this->memoryLimit) {
            return sprintf('memory limit (%s) reached', static::humanBytes($this->memoryLimit));
        }

        return null;
    }

    protected function isWaiting(int $jobId): bool
    {
        # Fresh read: runJob() may have changed the status in the database
        $status = QueuedJobDescriptor::get()->filter('ID', $jobId)->column('JobStatus');

        return ($status[0] ?? null) === QueuedJob::STATUS_WAIT;
    }

    /**
     * Make sure THIS process does not drain the IMMEDIATE queue when it exits.
     *
     * QueuedJobService's constructor registers onShutdown() on every CLI process while
     * use_shutdown_function is true (the default), and onShutdown() runs processJobQueue(IMMEDIATE):
     * every pending immediate job, not only ours (upstream QueuedJobService::__construct() and
     * onShutdown()). For the `--job=N` mode of
     * the per-job spawn (removed in 1.7.0) that was "bug 3": a spawn meant for one job ran the whole
     * immediate queue. A worker has no use for the drain, since it processes its queues itself.
     *
     * The setting is read in the constructor, so it only works while the service has not been
     * instantiated yet in this process; the worker calls this first thing. A registered shutdown
     * function cannot be removed, so if something did instantiate the service earlier, all this
     * can do is say so.
     */
    protected function disableShutdownDrain(): void
    {
        if (static::serviceAlreadyInstantiated()) {
            $this->output(
                'Warning: QueuedJobService was instantiated before the worker started, so its shutdown '
                . 'handler may drain the immediate queue when this process exits.'
            );
        }
        Config::modify()->set(QueuedJobService::class, 'use_shutdown_function', false);
    }

    /**
     * Whether the Injector already holds a QueuedJobService singleton. Read-only reflection on the
     * Injector's private service cache; returns false if that ever changes shape.
     */
    protected static function serviceAlreadyInstantiated(): bool
    {
        try {
            $injector = \SilverStripe\Core\Injector\Injector::inst();
            $property = new \ReflectionProperty($injector, 'serviceCache');
            # setAccessible() is a no-op since PHP 8.1 (reflection reaches non-public members without it) and deprecated in PHP 8.5.
            // $property->setAccessible(true);
            $cache = $property->getValue($injector);

            return is_array($cache) && isset($cache[QueuedJobService::class]);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * SIGTERM/SIGINT/SIGQUIT: finish the current job STEP, then exit. Needs ext-pcntl; without it
     * the signal ends the process the usual way, and the job is recovered by the health check.
     */
    protected function registerSignalHandlers(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
            pcntl_signal($signal, [$this, 'handleSignal']);
        }
    }

    /**
     * Signal handler. Public so pcntl can call it (and tests can).
     */
    public function handleSignal(int $signal): void
    {
        $this->signalReason = sprintf('received signal %d', $signal);

        # Stop the running job after its current step, through upstream's own time-limit path:
        # runJob() checks hasPassedTimeLimit() after every process() call, and when it is true it
        # sets the job to Waiting and releases its lock (releaseJobLock()), so the next worker
        # resumes it at the next step. hasPassedTimeLimit() is `now > startedAt + time_limit`; a
        # NEGATIVE limit makes that true at once whatever startedAt is (it is never in the
        # future). This config change is inside runJob()'s Config::nest(), so it ends with the job.
        # Between jobs there is no job to stop, and the worker simply exits.
        Config::modify()->set(QueuedJobService::class, 'time_limit', -1);
    }

    /**
     * @return string[] queue constants in the given order, without duplicates
     */
    public static function parseQueues(string $queues): array
    {
        $parsed = [];
        foreach (array_filter(array_map('trim', explode(',', $queues))) as $name) {
            $queue = AbstractQueuedJob::getQueue($name);
            if ($queue === null) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown queue "%s"; use immediate, queued or large (or 1, 2, 3).',
                    $name
                ));
            }
            $parsed[] = (string) $queue;
        }
        if (!$parsed) {
            throw new InvalidArgumentException('No queue given.');
        }

        return array_values(array_unique($parsed));
    }

    /**
     * "512M", "1G", "524288K" or bytes with a "B" suffix. A bare number is MEGABYTES, as with
     * Laravel's --memory. 0 means no limit.
     */
    public static function parseMemory(string $memory): int
    {
        $memory = strtolower(trim($memory));
        if (!preg_match('#^(\d+(?:\.\d+)?)\s*([bkmg]?)$#', $memory, $matches)) {
            throw new InvalidArgumentException(sprintf('memory must be like 512M or 1G, got "%s".', $memory));
        }
        $multiplier = ['b' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824, '' => 1048576][$matches[2]];

        return (int) round((float) $matches[1] * $multiplier);
    }

    /**
     * The limit QueuedJobService parks jobs at: its memory_limit config, else PHP's memory_limit
     * (mirrors the protected QueuedJobService::getMemoryLimit()). Bytes; 0 = no limit.
     */
    public static function serviceMemoryLimit(): int
    {
        $configured = Config::inst()->get(QueuedJobService::class, 'memory_limit');
        $limit = static::parseIniBytes((string) $configured);
        if ($limit > 0) {
            return $limit;
        }

        return max(0, static::parseIniBytes((string) ini_get('memory_limit')));
    }

    /**
     * php.ini style: a bare number is bytes, -1 is unlimited (returned as 0).
     */
    protected static function parseIniBytes(string $value): int
    {
        $value = strtolower(trim($value));
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $unit = substr($value, -1);
        $number = (float) $value;
        switch ($unit) {
            case 'g':
                return (int) round($number * 1073741824);
            case 'm':
                return (int) round($number * 1048576);
            case 'k':
                return (int) round($number * 1024);
            default:
                return (int) round($number);
        }
    }

    /**
     * A flag option: true, 1, '1', 'true', 'yes' or 'on'.
     */
    protected static function isTruthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function queueName(string $queue): string
    {
        return [
            QueuedJob::IMMEDIATE => 'immediate',
            QueuedJob::QUEUED => 'queued',
            QueuedJob::LARGE => 'large',
        ][$queue] ?? $queue;
    }

    protected static function humanBytes(int $bytes): string
    {
        return sprintf('%.0fM', $bytes / 1048576);
    }

    public function getJobsRun(): int
    {
        return $this->jobsRun;
    }

    protected function output(string $message): void
    {
        ($this->write)($message);
    }
}
