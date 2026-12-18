<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Api\Job\NewJob;

interface JobRepositoryInterface
{
    public function create(NewJob $newJob): int;

    public function getById(int $jobId): ?Job;

    /**
     * The next job that is queued or was running when the last run ended, after the given job; when no
     * job comes after it, the oldest. Jobs take turns this way, so one big job does not hold up the rest.
     */
    public function nextRunnable(int $afterJobId = 0): ?Job;

    /**
     * Start or continue a queued or running job. False when the job was paused, cancelled or
     * finished in the meantime.
     */
    public function markRunning(int $jobId): bool;

    public function changeStatus(int $jobId, JobStatus $status, string $message = ''): void;

    /**
     * Moves the scheduled jobs whose moment has come to the queue
     *
     * @return list<int> The jobs released
     */
    public function releaseDueJobs(): array;

    /**
     * Change the status only when the job is currently in one of the given statuses. False when it
     * was not, e.g. because it finished before the admin pressed pause.
     *
     * @param list<JobStatus> $from
     */
    public function transition(int $jobId, array $from, JobStatus $to, string $message = ''): bool;

    /**
     * @param array<string, int> $counts item status => number of items
     */
    public function updateCounters(int $jobId, array $counts): void;

    public function addAiTokens(int $jobId, int $tokens): void;

    public function raiseAiTokenBudget(int $jobId, int $budget): void;

    /**
     * The test batch is done: the job no longer pauses for it
     */
    public function clearPauseAfterItems(int $jobId): void;

    /**
     * An admin resumed a job that stopped because too many items failed: the failure check starts
     * counting again from here
     */
    public function acceptFailuresSoFar(int $jobId, int $done, int $failed): void;
}
