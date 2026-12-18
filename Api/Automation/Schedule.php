<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;


/**
 * When an automation runs, in words a merchant uses: every N minutes, every hour, every day at a
 * time, or every week on a day at a time. Times are in the store's timezone.
 */
final class Schedule
{
    public const EVERY_MINUTES = 'every_minutes';
    public const HOURLY = 'hourly';
    public const DAILY = 'daily';
    public const WEEKLY = 'weekly';

    public const MIN_INTERVAL_MINUTES = 5;

    private const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
    private const MAX_INTERVAL_MINUTES = 1440;
    private const MINUTES_PER_HOUR = 60;

    private function __construct(
        public readonly string $frequency,
        public readonly int $hour,
        public readonly int $minute,
        public readonly int $weekday,
        public readonly int $intervalMinutes
    ) {
    }

    /**
     * @param array<string, mixed> $params frequency, time ("07:30"), weekday (1 = Monday), interval_minutes
     * @throws AutomationException
     */
    public static function fromArray(array $params): self
    {
        $frequency = (string)($params['frequency'] ?? '');
        if (!in_array($frequency, [self::EVERY_MINUTES, self::HOURLY, self::DAILY, self::WEEKLY], true)) {
            throw AutomationException::because('The schedule needs a frequency: every_minutes, hourly, daily or weekly.');
        }

        [$hour, $minute] = self::time((string)($params['time'] ?? '08:00'));
        $weekday = (int)($params['weekday'] ?? 1);
        $interval = (int)($params['interval_minutes'] ?? 60);

        if ($frequency === self::WEEKLY && !isset(self::WEEKDAYS[$weekday])) {
            throw AutomationException::because('weekday must be 1 (Monday) to 7 (Sunday).');
        }
        if ($frequency === self::EVERY_MINUTES && ($interval < self::MIN_INTERVAL_MINUTES || $interval > self::MAX_INTERVAL_MINUTES)) {
            throw AutomationException::because(sprintf(
                'interval_minutes must be between %d and %d.',
                self::MIN_INTERVAL_MINUTES,
                self::MAX_INTERVAL_MINUTES
            ));
        }

        return new self($frequency, $hour, $minute, $weekday, $interval);
    }

    public function isMoreOftenThanHourly(): bool
    {
        return $this->frequency === self::EVERY_MINUTES && $this->intervalMinutes < self::MINUTES_PER_HOUR;
    }

    /**
     * The first run after the given moment, as a moment in UTC
     */
    public function nextRunAfter(\DateTimeImmutable $after, \DateTimeZone $storeTimezone): \DateTimeImmutable
    {
        $local = $after->setTimezone($storeTimezone);
        $next = match ($this->frequency) {
            self::EVERY_MINUTES => $this->nextInterval($local),
            self::HOURLY => $this->nextHourly($local),
            self::DAILY => $this->nextDaily($local),
            default => $this->nextWeekly($local),
        };

        return $next->setTimezone(new \DateTimeZone('UTC'));
    }

    public function describe(): string
    {
        $time = sprintf('%02d:%02d', $this->hour, $this->minute);

        return (string)match ($this->frequency) {
            self::EVERY_MINUTES => __('Every %1 minutes', $this->intervalMinutes),
            self::HOURLY => __('Every hour at :%1', sprintf('%02d', $this->minute)),
            self::DAILY => __('Every day at %1', $time),
            default => __('Every %1 at %2', $this->weekdayName(), $time),
        };
    }

    private function weekdayName(): string
    {
        return (string)match ($this->weekday) {
            1 => __('Monday'),
            2 => __('Tuesday'),
            3 => __('Wednesday'),
            4 => __('Thursday'),
            5 => __('Friday'),
            6 => __('Saturday'),
            default => __('Sunday'),
        };
    }

    /**
     * @return array{frequency: string, time: string, weekday: int, interval_minutes: int}
     */
    public function toArray(): array
    {
        return [
            'frequency' => $this->frequency,
            'time' => sprintf('%02d:%02d', $this->hour, $this->minute),
            'weekday' => $this->weekday,
            'interval_minutes' => $this->intervalMinutes,
        ];
    }

    /**
     * @return array{int, int}
     * @throws AutomationException
     */
    private static function time(string $time): array
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($time), $matches) !== 1) {
            throw AutomationException::because(sprintf('"%s" is not a time like 07:30.', $time));
        }

        return [(int)$matches[1], (int)$matches[2]];
    }

    private function nextInterval(\DateTimeImmutable $local): \DateTimeImmutable
    {
        $seconds = $this->intervalMinutes * 60;
        $timestamp = intdiv($local->getTimestamp(), $seconds) * $seconds + $seconds;

        return $local->setTimestamp($timestamp);
    }

    private function nextHourly(\DateTimeImmutable $local): \DateTimeImmutable
    {
        $candidate = $local->setTime((int)$local->format('G'), $this->minute);

        return $candidate > $local ? $candidate : $candidate->modify('+1 hour');
    }

    private function nextDaily(\DateTimeImmutable $local): \DateTimeImmutable
    {
        $candidate = $local->setTime($this->hour, $this->minute);

        return $candidate > $local ? $candidate : $candidate->modify('+1 day')->setTime($this->hour, $this->minute);
    }

    private function nextWeekly(\DateTimeImmutable $local): \DateTimeImmutable
    {
        $daysAhead = ($this->weekday - (int)$local->format('N') + 7) % 7;
        $candidate = $local->modify(sprintf('+%d days', $daysAhead))->setTime($this->hour, $this->minute);

        return $candidate > $local ? $candidate : $candidate->modify('+7 days')->setTime($this->hour, $this->minute);
    }
}
