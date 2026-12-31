<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Time\StoreTimezoneInterface;

final class FakeStoreTimezone implements StoreTimezoneInterface
{
    public function __construct(
        private readonly string $timezone = 'Europe/Amsterdam'
    ) {
    }

    public function format(\DateTimeImmutable $moment): string
    {
        return (string)(new \IntlDateFormatter('en_US', \IntlDateFormatter::MEDIUM, \IntlDateFormatter::MEDIUM, $this->timezone))
            ->format($moment);
    }

    public function timezone(): \DateTimeZone
    {
        return new \DateTimeZone($this->timezone);
    }
}
