<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use MagoAssistant\Mago\Service\Job\JobRunner;

/**
 * Handles the mago.jobs.run messages. The message only says that there is work; the runner takes the
 * waiting jobs in order, the same way cron does, and the shared lock keeps the two from overlapping.
 */
class RunJobsConsumer
{
    public function __construct(
        private readonly JobRunner $jobRunner
    ) {
    }

    public function execute(string $jobId): void
    {
        $this->jobRunner->runUntilIdle();
    }
}
