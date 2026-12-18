<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;

final class Automation
{
    /**
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $state What the last run saw, e.g. the products that were sold out
     */
    public function __construct(
        public readonly int $id,
        public readonly int $adminUserId,
        public readonly string $name,
        public readonly string $type,
        public readonly array $definition,
        public readonly Schedule $schedule,
        public readonly Recipients $recipients,
        public readonly array $state,
        public readonly AutomationStatus $status,
        public readonly string $statusMessage
    ) {
    }
}
