<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use Magento\Framework\Lock\LockManagerInterface;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobHandlerInterface;
use MagoAssistant\Mago\Api\Job\JobItem;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\ChangeLog\ChangeLogInterface;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Service\Acl\PermissionCacheInterface;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Time\MonotonicClockInterface;

/**
 * Works through queued jobs, one batch at a time, until the time budget is spent. Jobs take turns:
 * after a batch of one job comes a batch of the next, so a big job does not hold up a small one that
 * was queued after it. One runner at a time: a run that finds the lock taken leaves the work to the
 * run that holds it.
 *
 * Each item is marked running before its handler is called and gets its outcome straight after, so
 * an interrupted run leaves exactly one item running per job. The next run marks that item as
 * needing checking and never processes it again: its write may or may not have happened.
 */
class JobRunner
{
    public const LOCK_NAME = 'mago_job_runner';

    /** The consumer stops after this and leaves what is left to the next message or cron */
    private const CONSUMER_BUDGET_SECONDS = 900;

    /** Longer than a cron slice, so the consumer takes over when cron is done instead of giving up */
    private const CONSUMER_LOCK_WAIT_SECONDS = 70;
    public const BATCH_SIZE = 20;

    public function __construct(
        private readonly JobsConfig $config,
        private readonly LockManagerInterface $lockManager,
        private readonly JobRepositoryInterface $jobs,
        private readonly JobItemRepositoryInterface $items,
        private readonly JobHandlerPool $handlerPool,
        private readonly JobPermission $permission,
        private readonly ActingAdmin $actingAdmin,
        private readonly ChangeLogInterface $changeLog,
        private readonly ErrorReporter $errorReporter,
        private readonly MonotonicClockInterface $clock,
        private readonly JobGuard $guard,
        private readonly JobStatusMessage $statusMessage,
        private readonly JobStarterInterface $jobStarter,
        private readonly PermissionCacheInterface $permissionCache
    ) {
    }

    /**
     * A slice of work from cron: stops after the time budget, so other cron tasks are not held up
     */
    public function run(): void
    {
        $this->runWithin($this->config->timeBudgetSeconds(), 0);
    }

    /**
     * Work from the queue consumer: goes on until no job waits, so a job runs through in one go. When
     * cron is busy with a slice, it waits for that to end and carries on.
     */
    public function runUntilIdle(): void
    {
        $this->runWithin(self::CONSUMER_BUDGET_SECONDS, self::CONSUMER_LOCK_WAIT_SECONDS);
    }

    private function runWithin(int $seconds, int $lockWaitSeconds): void
    {
        if (!$this->config->isEnabled() || !$this->lockManager->lock(self::LOCK_NAME, $lockWaitSeconds)) {
            return;
        }

        try {
            $deadline = $this->clock->seconds() + $seconds;
            $lastJobId = 0;
            while (!$this->isPast($deadline) && ($job = $this->jobs->nextRunnable($lastJobId)) !== null) {
                $this->takeTurn($job, $deadline);
                $lastJobId = $job->id;
            }
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * One batch of the job, or finishing it when no item is left
     */
    private function takeTurn(Job $job, float $deadline): void
    {
        $handler = $this->handlerPool->get($job->type);
        if ($handler === null) {
            $this->items->moveAll($job->id, ItemStatus::Pending, ItemStatus::NotStarted, (string)__('The job could not start.'));
            $this->items->moveAll($job->id, ItemStatus::Approved, ItemStatus::NotStarted, (string)__('The job could not start.'));
            $this->refreshCounters($job->id);
            $this->jobs->changeStatus(
                $job->id,
                JobStatus::Failed,
                (string)__('This job could not start because the part of Mago that runs it ("%1") is not available. Nothing was changed.', $job->type)
            );

            return;
        }

        if (!$this->jobs->markRunning($job->id)) {
            return;
        }
        $this->resolveInterruptedItems($job);

        if ($this->isPast($deadline) || !$this->isStillRunning($job->id) || !$this->mayContinue($job, $handler)) {
            return;
        }

        $batch = $this->items->itemsWithStatus($job->id, ItemStatus::Approved, self::BATCH_SIZE)
            ?: $this->items->itemsWithStatus($job->id, ItemStatus::Pending, self::BATCH_SIZE);
        if ($batch === []) {
            $this->finish($job);

            return;
        }

        $this->processBatch($job, $handler, $batch, $deadline);
        $this->refreshCounters($job->id);
    }

    /**
     * @param list<JobItem> $batch
     */
    private function processBatch(Job $job, JobHandlerInterface $handler, array $batch, float $deadline): void
    {
        foreach ($batch as $item) {
            if ($this->isPast($deadline) || !$this->isStillRunning($job->id)) {
                return;
            }

            $this->items->markItemRunning($item->id);
            $outcome = $this->actingAdmin->runAs($job->adminUserId, fn (): ItemOutcome => $this->process($handler, $job, $item));
            $this->items->saveOutcome($item->id, $outcome);
            if ($outcome->status !== ItemStatus::Proposed) {
                $this->changeLog->recordJobItem($job, $item, $outcome);
            }
            $this->jobs->addAiTokens($job->id, $outcome->aiTokens);

            if ($this->pauseAtCheckpoint($job->id)) {
                return;
            }
        }
    }

    private function pauseAtCheckpoint(int $jobId): bool
    {
        $job = $this->jobs->getById($jobId);
        $stop = $job === null ? null : $this->guard->stop($job, $this->items->countByStatus($jobId));
        if ($stop === null) {
            return false;
        }

        if ($stop->isTestBatch) {
            $this->jobs->clearPauseAfterItems($jobId);
        }
        $this->jobs->transition($jobId, [JobStatus::Running], JobStatus::Paused, $stop->message);

        return true;
    }

    private function process(JobHandlerInterface $handler, Job $job, JobItem $item): ItemOutcome
    {
        try {
            return $handler->processItem($job, $item);
        } catch (\Throwable $exception) {
            return ItemOutcome::failed($this->errorReporter->reportToolFailure('JobRunner', $exception));
        }
    }

    private function resolveInterruptedItems(Job $job): void
    {
        $outcome = ItemOutcome::unverified((string)__(
            'Mago was interrupted while saving this product, so it is not sure the change was saved. '
            . 'Open the product to check, then mark it as checked or ask Mago again.'
        ));

        foreach ($this->items->itemsWithStatus($job->id, ItemStatus::Running, PHP_INT_MAX) as $item) {
            $this->items->saveOutcome($item->id, $outcome);
            $this->changeLog->recordJobItem($job, $item, $outcome);
        }
    }

    private function mayContinue(Job $job, JobHandlerInterface $handler): bool
    {
        $this->permissionCache->forget();
        $denial = $this->permission->denialReason($job, $handler);
        if ($denial === null) {
            return true;
        }

        $this->jobs->transition($job->id, [JobStatus::Running], JobStatus::Paused, $denial);

        return false;
    }

    private function isStillRunning(int $jobId): bool
    {
        return $this->jobs->getById($jobId)?->status === JobStatus::Running;
    }

    private function finish(Job $job): void
    {
        $counts = $this->items->countByStatus($job->id);
        $this->jobs->updateCounters($job->id, $counts);

        if (($counts[ItemStatus::Proposed->value] ?? 0) > 0) {
            $this->jobs->transition($job->id, [JobStatus::Running], JobStatus::Paused, $this->statusMessage->forProposals($counts));
            $this->requeueLateApprovals($job->id);

            return;
        }

        $this->jobs->transition($job->id, [JobStatus::Running], JobStatus::Completed, $this->statusMessage->forFinished($counts));
        $this->requeueLateApprovals($job->id);
    }

    /**
     * An admin may approve a proposal while the job is finishing. If that lands after the last batch
     * was read, the job would end with an approved change nobody saves: put it back in the queue.
     */
    private function requeueLateApprovals(int $jobId): void
    {
        $counts = $this->items->countByStatus($jobId);
        if (($counts[ItemStatus::Approved->value] ?? 0) === 0) {
            return;
        }

        $this->jobs->updateCounters($jobId, $counts);
        if ($this->jobs->transition($jobId, [JobStatus::Completed, JobStatus::Paused], JobStatus::Queued)) {
            $this->jobStarter->start($jobId);
        }
    }

    private function refreshCounters(int $jobId): void
    {
        $this->jobs->updateCounters($jobId, $this->items->countByStatus($jobId));
    }

    private function isPast(float $deadline): bool
    {
        return $this->clock->seconds() >= $deadline;
    }
}
