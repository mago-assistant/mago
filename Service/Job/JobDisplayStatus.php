<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;

/**
 * The status an admin should see: a completed job with failures is not simply "Completed", and a
 * paused job with proposals waits for the admin, not for the system.
 */
final class JobDisplayStatus
{
    public const COMPLETED_WITH_PROBLEMS = 'completed_with_problems';
    public const WAITING_FOR_APPROVAL = 'waiting_for_approval';

    private function __construct(
        public readonly string $code,
        public readonly string $label,
        public readonly bool $needsAttention
    ) {
    }

    /**
     * @param array<string, int> $counts item status => number of items
     */
    public static function of(JobStatus $status, array $counts): self
    {
        $problems = ($counts[ItemStatus::Failed->value] ?? 0) + ($counts[ItemStatus::Unverified->value] ?? 0);
        $proposals = $counts[ItemStatus::Proposed->value] ?? 0;

        return match (true) {
            $status === JobStatus::Paused && $proposals > 0 => new self(self::WAITING_FOR_APPROVAL, (string)__('Waiting for approval'), true),
            $status === JobStatus::Completed && $problems > 0 => new self(self::COMPLETED_WITH_PROBLEMS, (string)__('Completed with problems'), true),
            default => new self($status->value, $status->label(), in_array($status, [JobStatus::Paused, JobStatus::Failed], true)),
        };
    }
}
