<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobItem;

interface JobItemRepositoryInterface
{
    /**
     * @return list<JobItem>
     */
    public function itemsWithStatus(int $jobId, ItemStatus $status, int $limit): array;

    public function markItemRunning(int $itemId): void;

    /**
     * Store the outcome; a proposed change is kept on the item so it can be written once approved
     */
    public function saveOutcome(int $itemId, ItemOutcome $outcome): void;

    /**
     * Move every item of the job from one status to another, e.g. pending to not started when the
     * job is cancelled
     */
    public function moveAll(int $jobId, ItemStatus $from, ItemStatus $to, string $message): int;

    /**
     * Move one item of the job from one status to another, as handled now. False when it was not in
     * that status.
     */
    public function moveItem(int $jobId, int $itemId, ItemStatus $from, ItemStatus $to, string $message): bool;

    /**
     * Replace the proposed value of one field, e.g. with the admin's own edit of a written text. Only
     * while the item still waits for approval and proposes that field.
     */
    public function reviseProposal(int $jobId, int $itemId, string $field, string $value, string $message): bool;

    /**
     * @return array<string, int> status => number of items
     */
    public function countByStatus(int $jobId): array;
}
