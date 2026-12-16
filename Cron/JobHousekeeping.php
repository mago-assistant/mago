<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Cron;

use MagoAssistant\Mago\Service\Job\JobHousekeeping as Housekeeping;

class JobHousekeeping
{
    public function __construct(
        private readonly Housekeeping $housekeeping
    ) {
    }

    public function execute(): void
    {
        $this->housekeeping->run();
    }
}
