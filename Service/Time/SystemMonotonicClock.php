<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Time;

class SystemMonotonicClock implements MonotonicClockInterface
{
    private const NANOSECONDS_PER_SECOND = 1_000_000_000;

    public function seconds(): float
    {
        return hrtime(true) / self::NANOSECONDS_PER_SECOND;
    }
}
