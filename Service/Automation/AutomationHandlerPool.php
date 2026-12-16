<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation;

use MagoAssistant\Mago\Api\Automation\AutomationHandlerInterface;

class AutomationHandlerPool
{
    /**
     * @param array<string, AutomationHandlerInterface> $handlers automation type => handler
     */
    public function __construct(
        private readonly array $handlers = []
    ) {
    }

    public function get(string $type): ?AutomationHandlerInterface
    {
        return $this->handlers[$type] ?? null;
    }

    /**
     * @return list<string>
     */
    public function types(): array
    {
        return array_keys($this->handlers);
    }
}
