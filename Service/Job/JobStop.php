<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

/**
 * Why a job pauses for the admin. A test batch stops once; a spent budget is raised when resumed.
 */
final class JobStop
{
    public function __construct(
        public readonly string $message,
        public readonly bool $isTestBatch = false,
        public readonly bool $isBudgetSpent = false
    ) {
    }
}
