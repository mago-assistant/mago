<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Time\MonotonicClockInterface;

/**
 * Stands still unless a test moves it forward
 */
final class FakeMonotonicClock implements MonotonicClockInterface
{
    private float $seconds = 1000.0;

    public function seconds(): float
    {
        return $this->seconds;
    }

    public function advance(float $seconds): void
    {
        $this->seconds += $seconds;
    }
}
