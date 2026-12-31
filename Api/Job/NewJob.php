<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

/**
 * A job to queue: what kind of work, who approved it and the items to work through. The job runs as
 * the approving admin, whose permissions are checked again before every batch.
 *
 * pauseAfterItems makes the job stop for a check after a test batch; aiTokenBudget makes it stop
 * once its AI calls used that many tokens. A definition key "max_failure_ratio" makes it stop when
 * more than that share of the items fail.
 *
 * A job that awaits approval starts with every item proposed: nothing runs until an admin approves
 * the changes on the job page. Each item then needs "proposed_changes" in its payload to show.
 */
final class NewJob
{
    /**
     * @param array<string, mixed> $definition
     * @param list<NewJobItem> $items
     */
    public function __construct(
        public readonly string $type,
        public readonly int $adminUserId,
        public readonly string $title,
        public readonly array $definition,
        public readonly array $items,
        public readonly ?int $conversationId = null,
        public readonly ?int $pauseAfterItems = null,
        public readonly ?int $aiTokenBudget = null,
        public readonly bool $awaitsApproval = false,
        public readonly ?\DateTimeImmutable $startsAt = null
    ) {
    }
}
