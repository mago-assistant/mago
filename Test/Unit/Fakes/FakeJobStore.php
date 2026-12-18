<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobItem;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Service\Job\JobGuard;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;

/**
 * Jobs and their items in memory, behaving like the two database repositories together
 */
final class FakeJobStore implements JobRepositoryInterface, JobItemRepositoryInterface
{
    private ?\DateTimeImmutable $now = null;

    /** @var array<int, Job> */
    private array $jobs = [];

    /** @var array<int, JobItem> */
    private array $items = [];

    /** @var array<int, string> */
    private array $itemMessages = [];

    /** @var array<int, array<string, int>> */
    private array $counters = [];

    public function create(NewJob $newJob): int
    {
        $jobId = count($this->jobs) + 1;
        $this->jobs[$jobId] = new Job(
            $jobId,
            $newJob->type,
            $newJob->adminUserId,
            $newJob->conversationId,
            $newJob->title,
            $newJob->definition,
            match (true) {
                $newJob->awaitsApproval => JobStatus::Paused,
                $newJob->startsAt !== null => JobStatus::Scheduled,
                default => JobStatus::Queued,
            },
            '',
            $newJob->pauseAfterItems,
            $newJob->aiTokenBudget,
            0,
            $newJob->startsAt
        );
        foreach ($newJob->items as $newItem) {
            $itemId = count($this->items) + 1;
            $this->items[$itemId] = new JobItem(
                $itemId,
                $jobId,
                $newItem->entityType,
                $newItem->entityRef,
                $newItem->payload,
                $newJob->awaitsApproval ? ItemStatus::Proposed : ItemStatus::Pending,
                $newItem->label
            );
        }

        return $jobId;
    }

    /**
     * @return list<Job>
     */
    public function allJobs(): array
    {
        return array_values($this->jobs);
    }

    public function getById(int $jobId): ?Job
    {
        return $this->jobs[$jobId] ?? null;
    }

    public function nextRunnable(int $afterJobId = 0): ?Job
    {
        $runnable = array_values(array_filter(
            $this->jobs,
            static fn (Job $job): bool => in_array($job->status, [JobStatus::Queued, JobStatus::Running], true)
        ));
        usort($runnable, static fn (Job $a, Job $b): int => $a->id <=> $b->id);
        $after = array_values(array_filter($runnable, static fn (Job $job): bool => $job->id > $afterJobId));

        return $after[0] ?? $runnable[0] ?? null;
    }

    public function markRunning(int $jobId): bool
    {
        return $this->transition($jobId, [JobStatus::Queued, JobStatus::Running], JobStatus::Running);
    }

    public function releaseDueJobs(): array
    {
        $due = array_keys(array_filter(
            $this->jobs,
            fn (Job $job): bool => $job->status === JobStatus::Scheduled && $job->startsAt !== null && $job->startsAt <= $this->now()
        ));
        array_map(fn (int $jobId) => $this->changeStatus($jobId, JobStatus::Queued), $due);

        return $due;
    }

    /**
     * The moment scheduled jobs are compared with; the real time unless a test sets one
     */
    public function at(\DateTimeImmutable $now): self
    {
        $this->now = $now;

        return $this;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function changeStatus(int $jobId, JobStatus $status, string $message = ''): void
    {
        $this->jobs[$jobId] = $this->withStatus($this->jobs[$jobId], $status, $message);
    }

    public function transition(int $jobId, array $from, JobStatus $to, string $message = ''): bool
    {
        $job = $this->jobs[$jobId] ?? null;
        if ($job === null || !in_array($job->status, $from, true)) {
            return false;
        }
        $this->jobs[$jobId] = $this->withStatus($job, $to, $message);

        return true;
    }

    public function updateCounters(int $jobId, array $counts): void
    {
        $this->counters[$jobId] = $counts;
    }

    public function addAiTokens(int $jobId, int $tokens): void
    {
        $job = $this->jobs[$jobId];
        $this->jobs[$jobId] = $this->withJob($job, $job->status, $job->statusMessage, $job->pauseAfterItems, $job->aiTokenBudget, $job->aiTokensUsed + $tokens);
    }

    public function raiseAiTokenBudget(int $jobId, int $budget): void
    {
        $job = $this->jobs[$jobId];
        $this->jobs[$jobId] = $this->withJob($job, $job->status, $job->statusMessage, $job->pauseAfterItems, $budget, $job->aiTokensUsed);
    }

    public function acceptFailuresSoFar(int $jobId, int $done, int $failed): void
    {
        $job = $this->jobs[$jobId];
        $this->jobs[$jobId] = new Job(
            $job->id,
            $job->type,
            $job->adminUserId,
            $job->conversationId,
            $job->title,
            [JobGuard::ACCEPTED_FAILURES => ['done' => $done, 'failed' => $failed]] + $job->definition,
            $job->status,
            $job->statusMessage,
            $job->pauseAfterItems,
            $job->aiTokenBudget,
            $job->aiTokensUsed
        );
    }

    public function clearPauseAfterItems(int $jobId): void
    {
        $job = $this->jobs[$jobId];
        $this->jobs[$jobId] = $this->withJob($job, $job->status, $job->statusMessage, null, $job->aiTokenBudget, $job->aiTokensUsed);
    }

    public function itemsWithStatus(int $jobId, ItemStatus $status, int $limit): array
    {
        $matching = array_values(array_filter(
            $this->items,
            static fn (JobItem $item): bool => $item->jobId === $jobId && $item->status === $status
        ));

        return array_slice($matching, 0, $limit);
    }

    public function markItemRunning(int $itemId): void
    {
        $this->items[$itemId] = $this->itemWithStatus($this->items[$itemId], ItemStatus::Running);
    }

    public function saveOutcome(int $itemId, ItemOutcome $outcome): void
    {
        if ($outcome->status === ItemStatus::Proposed) {
            $item = $this->items[$itemId];
            $proposal = [];
            foreach ($outcome->changes as $change) {
                $proposal[$change->field] = $change->newValue;
            }
            $this->items[$itemId] = new JobItem($item->id, $item->jobId, $item->entityType, $item->entityRef, ['proposal' => $proposal] + $item->payload, $item->status, $item->label);
        }
        $this->items[$itemId] = $this->itemWithStatus($this->items[$itemId], $outcome->status);
        $this->itemMessages[$itemId] = $outcome->message;
    }

    public function reviseProposal(int $jobId, int $itemId, string $field, string $value, string $message): bool
    {
        $item = $this->items[$itemId] ?? null;
        $proposal = $item?->payload['proposal'] ?? [];
        if ($item === null || $item->jobId !== $jobId || $item->status !== ItemStatus::Proposed || !array_key_exists($field, $proposal)) {
            return false;
        }

        $this->items[$itemId] = new JobItem(
            $item->id,
            $item->jobId,
            $item->entityType,
            $item->entityRef,
            ['proposal' => [$field => $value] + $proposal] + $item->payload,
            $item->status,
            $item->label
        );
        $this->itemMessages[$itemId] = $message;

        return true;
    }

    public function moveAll(int $jobId, ItemStatus $from, ItemStatus $to, string $message): int
    {
        $moved = $this->itemsWithStatus($jobId, $from, PHP_INT_MAX);
        foreach ($moved as $item) {
            $this->items[$item->id] = $this->itemWithStatus($item, $to);
            $this->itemMessages[$item->id] = $message;
        }

        return count($moved);
    }

    public function moveItem(int $jobId, int $itemId, ItemStatus $from, ItemStatus $to, string $message): bool
    {
        $item = $this->items[$itemId] ?? null;
        if ($item === null || $item->jobId !== $jobId || $item->status !== $from) {
            return false;
        }
        $this->items[$itemId] = $this->itemWithStatus($item, $to);
        $this->itemMessages[$itemId] = $message;

        return true;
    }

    public function countByStatus(int $jobId): array
    {
        return array_count_values(array_map(
            static fn (JobItem $item): string => $item->status->value,
            array_filter($this->items, static fn (JobItem $item): bool => $item->jobId === $jobId)
        ));
    }

    public function itemStatus(int $itemId): ItemStatus
    {
        return $this->items[$itemId]->status;
    }

    public function itemLabel(int $itemId): string
    {
        return $this->items[$itemId]->label;
    }

    public function itemMessage(int $itemId): string
    {
        return $this->itemMessages[$itemId] ?? '';
    }

    /**
     * @return array<string, int>
     */
    public function counters(int $jobId): array
    {
        return $this->counters[$jobId] ?? [];
    }

    /**
     * An item left running, as an interrupted run leaves it
     */
    public function givenItemWasRunning(int $itemId): void
    {
        $this->markItemRunning($itemId);
    }

    private function withStatus(Job $job, JobStatus $status, string $message): Job
    {
        return $this->withJob($job, $status, $message, $job->pauseAfterItems, $job->aiTokenBudget, $job->aiTokensUsed);
    }

    private function withJob(Job $job, JobStatus $status, string $message, ?int $pauseAfter, ?int $budget, int $tokensUsed): Job
    {
        return new Job(
            $job->id,
            $job->type,
            $job->adminUserId,
            $job->conversationId,
            $job->title,
            $job->definition,
            $status,
            $message,
            $pauseAfter,
            $budget,
            $tokensUsed,
            $job->startsAt
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function itemPayload(int $itemId): array
    {
        return $this->items[$itemId]->payload;
    }

    private function itemWithStatus(JobItem $item, ItemStatus $status): JobItem
    {
        return new JobItem($item->id, $item->jobId, $item->entityType, $item->entityRef, $item->payload, $status, $item->label);
    }
}
