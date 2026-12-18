<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Cron;

use MagoAssistant\Mago\Service\Job\JobRunner;

class RunJobs
{
    public function __construct(
        private readonly JobRunner $jobRunner
    ) {
    }

    public function execute(): void
    {
        $this->jobRunner->run();
    }
}
