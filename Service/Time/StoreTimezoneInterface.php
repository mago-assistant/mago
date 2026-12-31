<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Time;

interface StoreTimezoneInterface
{
    /**
     * The timezone the store is configured in, which schedules are written in
     */
    public function timezone(): \DateTimeZone;

    /**
     * A moment in the store's timezone and the admin locale, the way admin pages show times
     */
    public function format(\DateTimeImmutable $moment): string;
}
