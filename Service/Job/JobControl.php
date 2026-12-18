<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;

/**
 * What an admin can do with a job from the monitoring page. A pause or cancel takes effect before
 * the runner's next item; the item being processed at that moment still finishes.
 */
class JobControl
{
    /**
     * The status of a job an admin paused, as written by pause() (the literal there is what phrase
     * collection finds); the job page tells what is left when it shows it
     */
    public const PAUSED_BY_ADMIN = 'Paused by an admin. Resume continues with the products it has not done yet.';

    public function __construct(
        private readonly JobRepositoryInterface $jobs,
        private readonly JobItemRepositoryInterface $items,
        private readonly JobStatusMessage $statusMessage,
        private readonly JobStarterInterface $jobStarter
    ) {
    }

    public function pause(int $jobId): bool
    {
        return $this->jobs->transition(
            $jobId,
            [JobStatus::Queued, JobStatus::Running],
            JobStatus::Paused,
            (string)__('Paused by an admin. Resume continues with the products it has not done yet.')
        );
    }

    /**
     * Continue a paused job. A job that stopped on its AI budget gets the same budget again.
     */
    public function resume(int $jobId): bool
    {
        $job = $this->jobs->getById($jobId);
        if ($job === null || !$this->jobs->transition($jobId, [JobStatus::Paused], JobStatus::Queued)) {
            return false;
        }

        if ($job->aiTokenBudget !== null && $job->aiTokensUsed >= $job->aiTokenBudget) {
            $this->jobs->raiseAiTokenBudget($jobId, $job->aiTokensUsed + $job->aiTokenBudget);
        }
        $counts = $this->items->countByStatus($jobId);
        $this->jobs->acceptFailuresSoFar($jobId, JobGuard::done($counts), JobGuard::failed($counts));
        $this->jobStarter->start($jobId);

        return true;
    }

    /**
     * Write the changes that wait for approval. The job goes back in the queue and its handler
     * writes each proposal, checking the product again first.
     */
    public function approveProposals(int $jobId): int
    {
        if (!$this->acceptsApprovals($jobId)) {
            return 0;
        }

        $approved = $this->items->moveAll($jobId, ItemStatus::Proposed, ItemStatus::Approved, '');
        if ($approved > 0) {
            $this->runApproved($jobId);
        }

        return $approved;
    }

    /**
     * Save one proposed change: the job runs it, then waits again for the proposals that are left
     */
    public function approveProposal(int $jobId, int $itemId, string $adminName): bool
    {
        $isApproved = $this->acceptsApprovals($jobId)
            && $this->items->moveItem($jobId, $itemId, ItemStatus::Proposed, ItemStatus::Approved, (string)__('Approved by %1.', $adminName));
        if ($isApproved) {
            $this->runApproved($jobId);
        }

        return $isApproved;
    }

    /**
     * Proposals can be approved while the job waits for them, and while it saves earlier approved ones
     */
    private function acceptsApprovals(int $jobId): bool
    {
        return in_array($this->jobs->getById($jobId)?->status, [JobStatus::Paused, JobStatus::Queued, JobStatus::Running], true);
    }

    private function runApproved(int $jobId): void
    {
        $this->jobs->transition($jobId, [JobStatus::Paused], JobStatus::Queued);
        $this->jobs->updateCounters($jobId, $this->items->countByStatus($jobId));
        $this->jobStarter->start($jobId);
    }

    /**
     * After a rejection the job either still waits for the remaining proposals, with a message that
     * counts them, or has nothing left and is done
     */
    private function refreshWaitingJob(int $jobId): void
    {
        $counts = $this->items->countByStatus($jobId);
        $this->jobs->updateCounters($jobId, $counts);
        $hasProposals = ($counts[ItemStatus::Proposed->value] ?? 0) > 0;
        $hasPending = ($counts[ItemStatus::Pending->value] ?? 0) + ($counts[ItemStatus::Approved->value] ?? 0) > 0;

        if ($hasProposals) {
            $this->jobs->transition($jobId, [JobStatus::Paused], JobStatus::Paused, $this->statusMessage->forProposals($counts));

            return;
        }
        if (!$hasPending) {
            $this->jobs->transition($jobId, [JobStatus::Paused], JobStatus::Completed, $this->statusMessage->forFinished($counts));
        }
    }

    /**
     * Expire every proposal of a job nobody decided on in time. A job with nothing else left is done.
     * Unlike a rejection, an expiry cannot be undone: the proposal may no longer fit the product.
     *
     * @return int How many changes expired
     */
    public function expireProposals(int $jobId, int $days): int
    {
        $expired = $this->items->moveAll(
            $jobId,
            ItemStatus::Proposed,
            ItemStatus::Expired,
            (string)($days === 1
                ? __('Nobody approved this within 1 day, so it expired and was not saved.')
                : __('Nobody approved this within %1 days, so it expired and was not saved.', $days))
        );
        if ($expired > 0) {
            $this->refreshWaitingJob($jobId);
        }

        return $expired;
    }

    public function cancel(int $jobId): bool
    {
        $isCancelled = $this->jobs->transition(
            $jobId,
            [JobStatus::Scheduled, JobStatus::Queued, JobStatus::Running, JobStatus::Paused],
            JobStatus::Cancelled,
            (string)__('Cancelled by an admin.')
        );
        if (!$isCancelled) {
            return false;
        }

        $this->items->moveAll($jobId, ItemStatus::Pending, ItemStatus::NotStarted, (string)__('The job was cancelled.'));
        $this->items->moveAll($jobId, ItemStatus::Approved, ItemStatus::NotStarted, (string)__('The job was cancelled before this approved change was saved.'));
        $this->items->moveAll($jobId, ItemStatus::Proposed, ItemStatus::Rejected, (string)__('Thrown away when the job was cancelled. Nothing was saved.'));
        $this->jobs->updateCounters($jobId, $this->items->countByStatus($jobId));

        return true;
    }

    /**
     * Leave out one proposed change: it is not saved, the other proposals are unaffected
     */
    public function rejectProposal(int $jobId, int $itemId, string $adminName): bool
    {
        $isRejected = $this->items->moveItem(
            $jobId,
            $itemId,
            ItemStatus::Proposed,
            ItemStatus::Rejected,
            (string)__('Rejected by %1, not saved.', $adminName)
        );
        if ($isRejected) {
            $this->refreshWaitingJob($jobId);
        }

        return $isRejected;
    }

    /**
     * Take back a rejection: the change is proposed again. A job that completed because its last
     * proposal was rejected waits for approval again.
     */
    public function undoRejection(int $jobId, int $itemId): bool
    {
        $isOpen = $this->acceptsApprovals($jobId) || $this->jobs->getById($jobId)?->status === JobStatus::Completed;
        $isUndone = $isOpen && $this->items->moveItem($jobId, $itemId, ItemStatus::Rejected, ItemStatus::Proposed, '');
        if ($isUndone) {
            $this->jobs->transition($jobId, [JobStatus::Completed], JobStatus::Paused);
            $this->refreshWaitingJob($jobId);
        }

        return $isUndone;
    }

    /**
     * An admin looked at a product whose change may or may not have been saved
     */
    public function markChecked(int $jobId, int $itemId, string $adminName): bool
    {
        $isChecked = $this->items->moveItem($jobId, $itemId, ItemStatus::Unverified, ItemStatus::Checked, (string)__('Checked by %1.', $adminName));
        if ($isChecked) {
            $counts = $this->items->countByStatus($jobId);
            $this->jobs->updateCounters($jobId, $counts);
            $this->jobs->transition($jobId, [JobStatus::Completed], JobStatus::Completed, $this->statusMessage->forFinished($counts));
        }

        return $isChecked;
    }

    /**
     * Queue the failed items of a finished job again. Items that need checking are left alone: their
     * write may have happened, so only an admin who checked them can decide.
     */
    public function retryFailed(int $jobId): int
    {
        $job = $this->jobs->getById($jobId);
        if ($job?->status !== JobStatus::Completed || $job->isAiBudgetSpent()) {
            return 0;
        }

        $retried = $this->items->moveAll($jobId, ItemStatus::Failed, ItemStatus::Pending, '');
        if ($retried === 0) {
            return 0;
        }

        $this->jobs->transition($jobId, [JobStatus::Completed], JobStatus::Queued);
        $this->jobs->updateCounters($jobId, $this->items->countByStatus($jobId));
        $this->jobStarter->start($jobId);

        return $retried;
    }

    /**
     * Tries one failed product again, the same way Retry does for all of them
     */
    public function retryItem(int $jobId, int $itemId): bool
    {
        $job = $this->jobs->getById($jobId);
        if ($job?->status !== JobStatus::Completed
            || $job->isAiBudgetSpent()
            || !$this->items->moveItem($jobId, $itemId, ItemStatus::Failed, ItemStatus::Pending, '')
        ) {
            return false;
        }

        $this->jobs->transition($jobId, [JobStatus::Completed], JobStatus::Queued);
        $this->jobs->updateCounters($jobId, $this->items->countByStatus($jobId));
        $this->jobStarter->start($jobId);

        return true;
    }
}
