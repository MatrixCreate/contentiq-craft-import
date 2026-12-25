<?php

namespace matrixcreate\contentiqimporter\jobs;

use Craft;
use craft\helpers\Queue as QueueHelper;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use matrixcreate\contentiqimporter\ContentIQImporter;
use matrixcreate\contentiqimporter\helpers\SyncQueueConfig;
use matrixcreate\contentiqimporter\helpers\UnsortedFiles;
use matrixcreate\contentiqimporter\models\SyncRun;
use matrixcreate\contentiqimporter\services\SyncRunService;
use Throwable;
use yii\queue\RetryableJobInterface;

/**
 * "Also import Unsorted files" — runs only when the person asked, between the
 * `lock` and `report` steps of `finalising`, so the pages are already
 * imported, acknowledged and locked.
 *
 * One execution takes at most one page of ContentiQ's list (fetched just
 * before use: the file addresses expire), records how far it is after each
 * file, and pushes itself again until the list ends. It never fails the run:
 * whatever goes wrong becomes a warning, and the report follows.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.48.0
 */
class UnsortedFilesJob extends BaseJob implements RetryableJobInterface
{
    // Constants
    // =========================================================================

    /** @var int Seconds before an execution hands on to the next (one file may run 300s past it). */
    private const TIME_BUDGET = 60;

    /** @var int Seconds to wait for another execution of this run to finish. */
    private const LOCK_WAIT = 15;

    /** @var int Queue ttr. */
    public const TTR = 600;

    /** @var int Times in a row ContentiQ may answer "too many requests" before giving up. */
    private const MAX_RATE_LIMITS = 10;

    /** @var string closeStalled(): the run was finished. */
    public const STALL_CLOSED = 'closed';

    /** @var string closeStalled(): a job still holds the run — touch nothing. */
    public const STALL_ALIVE = 'alive';

    /** @var string closeStalled(): not stopped at the Unsorted files — the caller's own handling applies. */
    public const STALL_OTHER = 'other';

    // Public Properties
    // =========================================================================

    /**
     * @var int
     */
    public int $runId;

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function execute($queue): void
    {
        $plugin    = ContentIQImporter::$plugin;
        $service   = $plugin->syncRuns;
        $mutex     = Craft::$app->getMutex();
        $mutexName = 'contentiq-unsorted-' . $this->runId;

        // A second copy of this job would download the same files. It waits,
        // because the job that pushed the next one may still be letting go —
        // giving up at once would end the chain.
        if (!$mutex->acquire($mutexName, self::LOCK_WAIT)) {
            return;
        }

        try {
            // Read only once the lock is held, so the progress is current.
            $this->_run($plugin, $service);
        } finally {
            $mutex->release($mutexName);
        }
    }

    /**
     * For a stale run with nothing queued: when it died at the Unsorted files
     * (or between them and the report), records that they stopped and writes
     * the report, so a run whose pages are imported is never failed for them.
     * The caller has already established that the run is dead.
     *
     * The job's own lock is asked for without waiting: if it is held, the
     * run is alive whatever its heartbeat says.
     *
     * @param SyncRun $run
     * @return string One of the STALL_* constants.
     */
    public static function closeStalled(SyncRun $run): string
    {
        $atUnsorted = $run->step === SyncRun::STEP_UNSORTED;
        $atReport   = $run->step === SyncRun::STEP_REPORT && !empty($run->state['unsorted']['done']);

        if ($run->phase !== SyncRun::PHASE_FINALISING || (!$atUnsorted && !$atReport)) {
            return self::STALL_OTHER;
        }

        $mutex     = Craft::$app->getMutex();
        $mutexName = 'contentiq-unsorted-' . $run->id;

        if (!$mutex->acquire($mutexName, 0)) {
            return self::STALL_ALIVE;
        }

        try {
            $service = ContentIQImporter::$plugin->syncRuns;
            // Read again under the lock: another tab may have closed it since.
            $run = $service->loadRun($run->id);

            if ($run === null || $run->phase !== SyncRun::PHASE_FINALISING) {
                return self::STALL_CLOSED;
            }

            if ($run->step === SyncRun::STEP_UNSORTED) {
                $progress = ($run->state['unsorted'] ?? []) + UnsortedFiles::start();

                $progress['warning'] = UnsortedFiles::STOPPED_WARNING;
                $progress['current'] = null;
                $progress['done']    = true;

                $state             = $service->getState($run->id);
                $state['unsorted'] = $progress;
                $service->setState($run->id, $state);
                $service->advance($run->id, SyncRun::PHASE_FINALISING, SyncRun::STEP_REPORT);
            }

            // Here, not queued: the sync asking for this must be able to start.
            (new FinaliseRunJob(['runId' => $run->id]))->execute(null);
        } catch (Throwable $e) {
            Craft::error('ContentIQImporter: could not close stalled run ' . $run->id . ' — ' . $e->getMessage(), __METHOD__);

            return self::STALL_OTHER;
        } finally {
            $mutex->release($mutexName);
        }

        return self::STALL_CLOSED;
    }

    /**
     * @inheritdoc
     */
    public function getTtr(): int
    {
        return self::TTR;
    }

    /**
     * @inheritdoc
     */
    public function canRetry($attempt, $error): bool
    {
        // Enough for a file that takes the worker down twice to be passed over.
        return $attempt <= 5;
    }

    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        return Translation::prep('contentiq-importer', 'Importing Unsorted files from ContentIQ');
    }

    // Private Methods
    // =========================================================================

    /**
     * One execution's work, under the lock.
     */
    private function _run(object $plugin, SyncRunService $service): void
    {
        $run = $service->loadRun($this->runId);

        if ($run === null || $run->phase !== SyncRun::PHASE_FINALISING) {
            return;
        }

        if ($run->step !== SyncRun::STEP_UNSORTED) {
            // Finished, but died before the report job was pushed.
            if ($run->step === SyncRun::STEP_REPORT && !empty($run->state['unsorted']['done'])) {
                $this->_pushReport($service);
            }

            return;
        }

        $progress = ($run->state['unsorted'] ?? []) + UnsortedFiles::start();

        try {
            chdir(Craft::getAlias('@webroot'));
            $service->touch($this->runId);
            // The lock step has already run: this run's own pages aren't locked here.
            $plugin->images->forgetLockedGalleries($service->syncedEntryIds($this->runId), $run->state['heldEntryIds'] ?? []);

            $response = $plugin->api->fetchUnfiledAssets($progress['after']);

            if ($response['status'] === 429 && $progress['rateLimits'] < self::MAX_RATE_LIMITS) {
                $progress['rateLimits']++;
                $this->_save($service, $progress);
                sleep(min(65, max(1, $response['retryAfter'] ?? 60)));
                $this->_pushSelf($service);

                return;
            }

            $page = $response['success'] ? UnsortedFiles::readPage($response['data'], $progress['after']) : null;

            if ($page === null) {
                Craft::warning('ContentIQImporter: Unsorted list failed — ' . ($response['error'] ?? 'unexpected response'), __METHOD__);

                $this->_finish($service, $progress, $response['status'] === 404
                    ? 'Unsorted files weren’t imported. This version of ContentiQ can’t send them.'
                    : 'Couldn’t get all the Unsorted files from ContentiQ. Sync again with “Also import Unsorted files” ticked to get the rest.');

                return;
            }

            $progress['rateLimits'] = 0;
            $startedAt = $progress['after'];
            $started   = time();

            $outcome = UnsortedFiles::runItems(
                $progress,
                $page['items'],
                function (array $item) use ($plugin, $service): array {
                    $service->touch($this->runId);
                    $result = $plugin->imports->importUnsortedFile($item);

                    if ($result['outcome'] === 'failed') {
                        Craft::warning('ContentIQImporter: Unsorted file ' . UnsortedFiles::name($item) . ' — ' . $result['reason'], __METHOD__);
                    }

                    return $result;
                },
                function (array $current) use ($service, &$progress): void {
                    $progress = $current;
                    $this->_save($service, $current);
                },
                static fn (): bool => time() - $started >= self::TIME_BUDGET,
            );

            $progress = $outcome['progress'];

            if ($outcome['complete']) {
                if ($page['next'] === null) {
                    $this->_finish($service, $progress);

                    return;
                }

                $progress['after'] = max($progress['after'], $page['next']);

                // A cursor that doesn't move would loop for ever.
                if ($progress['after'] <= $startedAt) {
                    $this->_finish($service, $progress, 'Couldn’t get all the Unsorted files from ContentiQ. Sync again with “Also import Unsorted files” ticked to get the rest.');

                    return;
                }

                $this->_save($service, $progress);
            }

            $this->_pushSelf($service);
        } catch (Throwable $e) {
            Craft::error('ContentIQImporter UnsortedFilesJob: ' . $e->getMessage() . "\n" . $e->getTraceAsString(), __METHOD__);

            $this->_finish($service, $progress, UnsortedFiles::STOPPED_WARNING);
        }
    }

    private function _save(SyncRunService $service, array $progress): void
    {
        $state             = $service->getState($this->runId);
        $state['unsorted'] = $progress;
        $service->setState($this->runId, $state);
    }

    private function _pushSelf(SyncRunService $service): void
    {
        $jobId = QueueHelper::push(new self(['runId' => $this->runId]), null, 0, self::TTR);
        $service->setQueueJobId($this->runId, $jobId !== null ? (int)$jobId : null);
    }

    /**
     * Records the outcome and goes on to the report.
     */
    private function _finish(SyncRunService $service, array $progress, ?string $warning = null): void
    {
        $progress['warning'] = $warning;
        $progress['current'] = null;
        $progress['done']    = true;

        $this->_save($service, $progress);
        $service->advance($this->runId, SyncRun::PHASE_FINALISING, SyncRun::STEP_REPORT);
        $this->_pushReport($service);
    }

    private function _pushReport(SyncRunService $service): void
    {
        $jobId = QueueHelper::push(new FinaliseRunJob(['runId' => $this->runId]), null, 0, SyncQueueConfig::finaliseTtr());
        $service->setQueueJobId($this->runId, $jobId !== null ? (int)$jobId : null);
    }
}
