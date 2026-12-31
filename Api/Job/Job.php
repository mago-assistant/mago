<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Job;

final class Job
{
    /**
     * @param array<string, mixed> $definition
     */
    public function __construct(
        public readonly int $id,
        public readonly string $type,
        public readonly int $adminUserId,
        public readonly ?int $conversationId,
        public readonly string $title,
        public readonly array $definition,
        public readonly JobStatus $status,
        public readonly string $statusMessage,
        public readonly ?int $pauseAfterItems = null,
        public readonly ?int $aiTokenBudget = null,
        public readonly int $aiTokensUsed = 0,
        public readonly ?\DateTimeImmutable $startsAt = null
    ) {
    }

    /**
     * The job used up its AI budget: it writes no more texts until an admin resumes it with a new one
     */
    public function isAiBudgetSpent(): bool
    {
        return $this->aiTokenBudget !== null && $this->aiTokensUsed >= $this->aiTokenBudget;
    }
}
