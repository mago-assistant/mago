<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

final class QueuedChanges
{
    public function __construct(
        public readonly int $jobId,
        public readonly bool $awaitsApproval
    ) {
    }
}
