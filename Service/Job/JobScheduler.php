<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;

/**
 * Queues a job for the cron runner, after checking it may run at all: jobs are switched on, a
 * handler exists for the type, the selection is within the limit and the approving admin holds the
 * permissions the work needs.
 */
class JobScheduler
{
    public function __construct(
        private readonly JobsConfig $config,
        private readonly JobHandlerPool $handlerPool,
        private readonly JobPermission $permission,
        private readonly JobRepositoryInterface $jobs,
        private readonly JobStarterInterface $jobStarter
    ) {
    }

    /**
     * @throws JobRejectedException
     */
    public function queue(NewJob $newJob): int
    {
        $this->assertAccepted($newJob);
        $jobId = $this->jobs->create($newJob);
        if (!$newJob->awaitsApproval && $newJob->startsAt === null) {
            $this->jobStarter->start($jobId);
        }

        return $jobId;
    }

    /**
     * Starts the scheduled jobs whose moment has come, through the queue like a job started right
     * away, so the consumer runs them in one go instead of in cron's short slices
     */
    public function startDueJobs(): void
    {
        array_map(fn (int $jobId) => $this->jobStarter->start($jobId), $this->jobs->releaseDueJobs());
    }

    /**
     * @throws JobRejectedException
     */
    public function assertAccepted(NewJob $newJob): void
    {
        if (!$this->config->isEnabled()) {
            throw new JobRejectedException(__('Background jobs are switched off in the Mago configuration.'));
        }

        $handler = $this->handlerPool->get($newJob->type);
        if ($handler === null) {
            throw new JobRejectedException(__('Mago has no handler for jobs of type "%1".', $newJob->type));
        }

        $this->assertItemCount($newJob);

        $denial = $this->permission->denialReason($this->asJob($newJob), $handler);
        if ($denial !== null) {
            throw new JobRejectedException(__('%1', $denial));
        }
    }

    private function assertItemCount(NewJob $newJob): void
    {
        $itemCount = count($newJob->items);
        if ($itemCount === 0) {
            throw new JobRejectedException(__('The selection is empty, so there is nothing to do.'));
        }

        $limit = $this->limitFor($newJob);
        if ($itemCount > $limit) {
            throw new JobRejectedException(__(
                'This job covers %1 items, more than the limit of %2 per job. Narrow the selection, '
                . 'or raise the limit under Stores > Configuration > Mago Assistant > General > Background Jobs.',
                $itemCount,
                $limit
            ));
        }
    }

    /**
     * A job with an AI budget has the AI work on every item
     */
    private function limitFor(NewJob $newJob): int
    {
        return $newJob->aiTokenBudget === null ? $this->config->maxItemsWithoutAi() : $this->config->maxItemsWithAi();
    }

    private function asJob(NewJob $newJob): Job
    {
        return new Job(
            0,
            $newJob->type,
            $newJob->adminUserId,
            $newJob->conversationId,
            $newJob->title,
            $newJob->definition,
            JobStatus::Queued,
            ''
        );
    }
}
