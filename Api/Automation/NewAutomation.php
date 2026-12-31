<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;

final class NewAutomation
{
    /**
     * @param array<string, mixed> $definition
     */
    public function __construct(
        public readonly int $adminUserId,
        public readonly string $name,
        public readonly string $type,
        public readonly array $definition,
        public readonly Schedule $schedule,
        public readonly Recipients $recipients
    ) {
    }
}
