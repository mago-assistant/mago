<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Psr\Clock\ClockInterface;

/**
 * A wall clock that stands still at the given UTC moment until a test moves it
 */
final class FakeClock implements ClockInterface
{
    private \DateTimeImmutable $now;

    public function __construct(string $utc = '2026-12-15 12:00:00')
    {
        $this->now = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function moveTo(string $utc): void
    {
        $this->now = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }
}
