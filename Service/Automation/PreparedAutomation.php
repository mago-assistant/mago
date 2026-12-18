<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation;

use MagoAssistant\Mago\Api\Automation\NewAutomation;

final class PreparedAutomation
{
    public function __construct(
        public readonly NewAutomation $automation,
        public readonly string $description,
        public readonly \DateTimeImmutable $firstRunAt,
        public readonly string $preview = ''
    ) {
    }
}
