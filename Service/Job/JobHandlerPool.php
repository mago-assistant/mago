<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use MagoAssistant\Mago\Api\Job\JobHandlerInterface;

class JobHandlerPool
{
    /**
     * @param array<string, JobHandlerInterface> $handlers job type => handler
     */
    public function __construct(
        private readonly array $handlers = []
    ) {
    }

    public function get(string $type): ?JobHandlerInterface
    {
        return $this->handlers[$type] ?? null;
    }
}
