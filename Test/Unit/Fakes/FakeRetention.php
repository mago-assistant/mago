<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Model\Housekeeping\RetentionInterface;

final class FakeRetention implements RetentionInterface
{
    /** @var array<string, int> what => older than days */
    private array $removed = [];

    public function removeFinishedJobs(int $olderThanDays): int
    {
        $this->removed['jobs'] = $olderThanDays;

        return 0;
    }

    public function removeChangeLog(int $olderThanDays): int
    {
        $this->removed['change_log'] = $olderThanDays;

        return 0;
    }

    public function removeAutomationRuns(int $olderThanDays): int
    {
        $this->removed['automation_runs'] = $olderThanDays;

        return 0;
    }

    /**
     * @return array<string, int>
     */
    public function removed(): array
    {
        return $this->removed;
    }
}
