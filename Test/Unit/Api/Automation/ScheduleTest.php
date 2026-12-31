<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Api\Automation;

use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Api\Automation\AutomationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase
{
    /**
     * @param array<string, mixed> $schedule
     */
    #[Test]
    #[DataProvider('nextRuns')]
    public function itWorksOutTheNextRunInTheStoreTimezone(array $schedule, string $nowUtc, string $expectedUtc): void
    {
        $next = Schedule::fromArray($schedule)->nextRunAfter(
            new \DateTimeImmutable($nowUtc, new \DateTimeZone('UTC')),
            new \DateTimeZone('Europe/Amsterdam')
        );

        self::assertSame($expectedUtc, $next->format('Y-m-d H:i'));
        self::assertSame('UTC', $next->getTimezone()->getName());
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function nextRuns(): array
    {
        return [
            'daily, later today' => [['frequency' => 'daily', 'time' => '07:30'], '2026-12-15 05:00', '2026-12-15 06:30'],
            'daily, already passed today' => [['frequency' => 'daily', 'time' => '07:30'], '2026-12-15 06:30', '2026-12-16 06:30'],
            'weekly on Monday' => [['frequency' => 'weekly', 'weekday' => 1, 'time' => '09:00'], '2026-12-15 12:00', '2026-12-21 08:00'],
            'weekly, the same day later' => [['frequency' => 'weekly', 'weekday' => 2, 'time' => '18:00'], '2026-12-15 12:00', '2026-12-15 17:00'],
            'hourly' => [['frequency' => 'hourly', 'time' => '00:15'], '2026-12-15 12:20', '2026-12-15 13:15'],
            'every 15 minutes' => [['frequency' => 'every_minutes', 'interval_minutes' => 15], '2026-12-15 12:07', '2026-12-15 12:15'],
            'across the summer time change' => [['frequency' => 'daily', 'time' => '07:30'], '2026-03-28 07:00', '2026-03-29 05:30'],
        ];
    }

    #[Test]
    public function itDescribesTheScheduleInWords(): void
    {
        self::assertSame('Every Monday at 09:00', Schedule::fromArray(['frequency' => 'weekly', 'weekday' => 1, 'time' => '9:00'])->describe());
        self::assertSame('Every day at 07:30', Schedule::fromArray(['frequency' => 'daily', 'time' => '07:30'])->describe());
        self::assertSame('Every 15 minutes', Schedule::fromArray(['frequency' => 'every_minutes', 'interval_minutes' => 15])->describe());
    }

    /**
     * @param array<string, mixed> $schedule
     */
    #[Test]
    #[DataProvider('invalidSchedules')]
    public function itRefusesAScheduleItCannotRun(array $schedule, string $reason): void
    {
        $this->expectException(AutomationException::class);
        $this->expectExceptionMessage($reason);

        Schedule::fromArray($schedule);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidSchedules(): array
    {
        return [
            'no frequency' => [[], 'needs a frequency'],
            'bad time' => [['frequency' => 'daily', 'time' => '25:00'], 'is not a time like 07:30'],
            'bad weekday' => [['frequency' => 'weekly', 'weekday' => 8], 'weekday must be 1 (Monday) to 7 (Sunday)'],
            'too often' => [['frequency' => 'every_minutes', 'interval_minutes' => 1], 'interval_minutes must be between 5 and 1440'],
        ];
    }
}
