<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

interface HealthProbeInterface
{
    /**
     * What is wrong, in one sentence for the merchant, or null when the check passes
     */
    public function problem(HealthCheck $check, \DateTimeImmutable $now): ?string;
}
