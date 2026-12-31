<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use MagoAssistant\Mago\Api\Job\JobStatus;

/**
 * The ways a merchant looks at the job list: what waits for them, what runs, what comes later, what
 * went wrong and what is done. One condition per view on the mago_job table, used by the grid's
 * "Show" filter and by the counts above the grid, so a count always matches the list it opens.
 */
enum JobView: string
{
    case WaitingForApproval = 'waiting_for_approval';
    case Running = 'running';
    case Scheduled = 'scheduled';
    case WithProblems = 'with_problems';
    case Done = 'done';
    case Stopped = 'stopped';

    public function label(): string
    {
        return (string)match ($this) {
            self::WaitingForApproval => __('Waiting for approval'),
            self::Running => __('Running'),
            self::Scheduled => __('Scheduled'),
            self::WithProblems => __('With problems'),
            self::Done => __('Done'),
            self::Stopped => __('Paused or cancelled'),
        };
    }

    /**
     * The SQL condition on the job table, aliased as $table
     */
    public function condition(string $table): string
    {
        return match ($this) {
            self::WaitingForApproval => sprintf("%1\$s.status = '%2\$s' AND %1\$s.proposed_items > 0", $table, JobStatus::Paused->value),
            self::Running => sprintf("%s.status IN ('%s', '%s')", $table, JobStatus::Queued->value, JobStatus::Running->value),
            self::Scheduled => sprintf("%s.status = '%s'", $table, JobStatus::Scheduled->value),
            self::WithProblems => sprintf(
                "(%1\$s.status = '%2\$s' OR %1\$s.failed_items + %1\$s.unverified_items > 0)",
                $table,
                JobStatus::Failed->value
            ),
            self::Done => sprintf(
                "%1\$s.status = '%2\$s' AND %1\$s.failed_items + %1\$s.unverified_items = 0",
                $table,
                JobStatus::Completed->value
            ),
            self::Stopped => sprintf(
                "((%1\$s.status = '%2\$s' AND %1\$s.proposed_items = 0) OR %1\$s.status = '%3\$s')",
                $table,
                JobStatus::Paused->value,
                JobStatus::Cancelled->value
            ),
        };
    }
}
