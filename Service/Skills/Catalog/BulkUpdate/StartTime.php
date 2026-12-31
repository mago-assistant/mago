<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Service\Time\StoreTimezoneInterface;
use Psr\Clock\ClockInterface;

/**
 * The moment a bulk update should start when the admin asks for later, given in the store's own
 * time like every other time the admin sees. Too soon is refused (it would start before anyone
 * read the card) and so is too far ahead (the products and permissions may have changed by then).
 */
class StartTime
{
    public const PARAM = 'start_at';
    private const FORMAT = 'Y-m-d H:i';
    private const MIN_MINUTES_AHEAD = 5;
    private const MAX_DAYS_AHEAD = 30;

    public function __construct(
        private readonly StoreTimezoneInterface $storeTimezone,
        private readonly ClockInterface $clock
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @return \DateTimeImmutable|null The moment in UTC, or null to start right away
     * @throws BulkUpdateException
     */
    public function fromParams(array $params): ?\DateTimeImmutable
    {
        $value = trim((string)($params[self::PARAM] ?? ''));
        if ($value === '') {
            return null;
        }

        $local = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value, $this->storeTimezone->timezone());
        if ($local === false || $local->format(self::FORMAT) !== $value) {
            throw BulkUpdateException::because(sprintf('start_at must be a date and time like 2026-12-21 07:00, not "%s".', $value));
        }
        $now = $this->clock->now();
        if ($local < $now->modify(sprintf('+%d minutes', self::MIN_MINUTES_AHEAD))) {
            throw BulkUpdateException::because(sprintf(
                'start_at must be at least %d minutes from now. To start right away, leave start_at out.',
                self::MIN_MINUTES_AHEAD
            ));
        }
        if ($local > $now->modify(sprintf('+%d days', self::MAX_DAYS_AHEAD))) {
            throw BulkUpdateException::because(sprintf('start_at can be at most %d days ahead.', self::MAX_DAYS_AHEAD));
        }

        return $local->setTimezone(new \DateTimeZone('UTC'));
    }

    public function describe(\DateTimeImmutable $moment): string
    {
        return sprintf('Starts on %s (store time), not now. Nothing changes before then; you can cancel it until it starts.', $this->storeTimezone->format($moment));
    }
}
