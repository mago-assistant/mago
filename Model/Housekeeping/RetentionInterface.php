<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Housekeeping;

/**
 * Removes records of background work once they are older than the shop wants to keep them
 */
interface RetentionInterface
{
    /**
     * Completed, failed and cancelled jobs with their items; their Change Log entries stay
     *
     * @return int How many jobs were removed
     */
    public function removeFinishedJobs(int $olderThanDays): int;

    public function removeChangeLog(int $olderThanDays): int;

    public function removeAutomationRuns(int $olderThanDays): int;
}
