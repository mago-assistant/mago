<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

/**
 * Asks for a job to be worked on now instead of at the next cron run
 */
interface JobStarterInterface
{
    public function start(int $jobId): void;
}
