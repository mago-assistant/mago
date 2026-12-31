<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Model\Job\UndoJobsInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;

/**
 * Finds undo jobs in the fake job store, the way the database does
 */
final class FakeUndoJobs implements UndoJobsInterface
{
    public function __construct(
        private readonly FakeJobStore $store
    ) {
    }

    public function openUndoJobOf(int $jobId): ?int
    {
        $open = array_filter(
            $this->store->allJobs(),
            static fn (Job $job): bool => ($job->definition[ProductUpdateJobHandler::REVERT_OF] ?? null) === $jobId && !$job->status->isFinished()
        );

        return $open === [] ? null : max(array_map(static fn (Job $job): int => $job->id, $open));
    }
}
