<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;

/**
 * How far a job got, worked out from its item counts. The job page and the job card in the chat show
 * the same numbers and words.
 */
final class JobProgress
{
    /**
     * @param array<string, int> $counts item status => number of items
     */
    private function __construct(
        public readonly JobStatus $status,
        public readonly JobDisplayStatus $displayStatus,
        private readonly array $counts
    ) {
    }

    /**
     * @param array<string, int> $counts item status => number of items
     */
    public static function of(JobStatus $status, array $counts): self
    {
        return new self($status, JobDisplayStatus::of($status, $counts), $counts);
    }

    public function total(): int
    {
        return array_sum($this->counts);
    }

    public function count(ItemStatus $status): int
    {
        return $this->counts[$status->value] ?? 0;
    }

    public function processed(): int
    {
        return $this->countWhere(static fn (ItemStatus $status): bool => $status->isProcessed());
    }

    public function saved(): int
    {
        return $this->countWhere(static fn (ItemStatus $status): bool => $status->isWritten());
    }

    public function isWaitingForApproval(): bool
    {
        return $this->displayStatus->code === JobDisplayStatus::WAITING_FOR_APPROVAL;
    }

    /**
     * Whether the job is still moving on its own, so whoever shows it should look again soon
     */
    public function isMoving(): bool
    {
        return in_array($this->status, [JobStatus::Queued, JobStatus::Running], true);
    }

    /**
     * While changes wait for approval, only what is saved counts as done
     */
    public function percentage(): int
    {
        $done = $this->isWaitingForApproval() ? $this->saved() : $this->processed();

        return $this->total() === 0 ? 0 : (int)floor($done / $this->total() * 100);
    }

    /**
     * How much is done, counting what waits for approval too: the lighter part of the bar
     */
    public function preparedPercentage(): int
    {
        return $this->total() === 0 ? 0 : (int)floor($this->processed() / $this->total() * 100);
    }

    public function text(): string
    {
        if ($this->isWaitingForApproval()) {
            return $this->approvalText();
        }
        if ($this->status === JobStatus::Queued) {
            return (string)__('Starts in a moment.');
        }
        if ($this->status === JobStatus::Scheduled) {
            return (string)__('Waits for its start time. Nothing is changed before then.');
        }

        return (string)($this->total() === 1
            ? __('%1 of 1 product processed (%2%)', $this->processed(), $this->percentage())
            : __('%1 of %2 products processed (%3%)', $this->processed(), $this->total(), $this->percentage()));
    }

    private function approvalText(): string
    {
        $proposed = $this->count(ItemStatus::Proposed);
        $rejected = $this->count(ItemStatus::Rejected);
        if ($this->processed() === $this->total() && $rejected === 0) {
            return (string)($this->total() === 1
                ? __('The change is ready: %1 waiting for your approval, %2 saved.', $proposed, $this->saved())
                : __('All %1 changes are ready: %2 waiting for your approval, %3 saved.', $this->total(), $proposed, $this->saved()));
        }
        if ($this->processed() === 1) {
            return (string)($rejected === 0
                ? __('1 change prepared: %1 waiting for your approval, %2 saved.', $proposed, $this->saved())
                : __('1 change prepared: %1 waiting for your approval, %2 rejected, %3 saved.', $proposed, $rejected, $this->saved()));
        }

        return (string)($rejected === 0
            ? __('%1 changes prepared: %2 waiting for your approval, %3 saved.', $this->processed(), $proposed, $this->saved())
            : __('%1 changes prepared: %2 waiting for your approval, %3 rejected, %4 saved.', $this->processed(), $proposed, $rejected, $this->saved()));
    }

    /**
     * @param callable(ItemStatus): bool $matches
     */
    private function countWhere(callable $matches): int
    {
        $total = 0;
        foreach ($this->counts as $status => $count) {
            $itemStatus = ItemStatus::tryFrom((string)$status);
            $total += $itemStatus !== null && $matches($itemStatus) ? $count : 0;
        }

        return $total;
    }
}
