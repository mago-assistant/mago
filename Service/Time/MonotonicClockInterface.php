<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Time;

interface MonotonicClockInterface
{
    /**
     * Seconds since an arbitrary point, only meaningful as a difference between two readings
     */
    public function seconds(): float;
}
