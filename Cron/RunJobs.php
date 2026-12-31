<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Cron;

use MagoAssistant\Mago\Service\Job\JobRunner;
use MagoAssistant\Mago\Service\Job\JobScheduler;

class RunJobs
{
    public function __construct(
        private readonly JobRunner $jobRunner,
        private readonly JobScheduler $jobScheduler
    ) {
    }

    public function execute(): void
    {
        $this->jobScheduler->startDueJobs();
        $this->jobRunner->run();
    }
}
