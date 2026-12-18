<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Time;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

class StoreTimezone implements StoreTimezoneInterface
{
    public function __construct(
        private readonly TimezoneInterface $timezone
    ) {
    }

    public function format(\DateTimeImmutable $moment): string
    {
        return $this->timezone->formatDateTime(
            $moment->setTimezone($this->timezone()),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::MEDIUM,
            null,
            $this->timezone->getConfigTimezone()
        );
    }

    public function timezone(): \DateTimeZone
    {
        return new \DateTimeZone($this->timezone->getConfigTimezone());
    }
}
