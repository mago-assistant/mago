<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Cron;

use MagoAssistant\Mago\Service\Automation\AutomationRunner;

class RunAutomations
{
    public function __construct(
        private readonly AutomationRunner $automationRunner
    ) {
    }

    public function execute(): void
    {
        $this->automationRunner->run();
    }
}
