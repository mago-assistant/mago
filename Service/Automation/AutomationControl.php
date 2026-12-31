<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation;

use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Service\Time\StoreTimezoneInterface;
use Psr\Clock\ClockInterface;

/**
 * What an admin can do with an automation from its page or the chat
 */
class AutomationControl
{
    public function __construct(
        private readonly AutomationRepositoryInterface $automations,
        private readonly ClockInterface $clock,
        private readonly StoreTimezoneInterface $storeTimezone
    ) {
    }

    public function pause(int $automationId, string $adminName): bool
    {
        $automation = $this->automations->getById($automationId);
        if ($automation === null || $automation->status === AutomationStatus::Paused) {
            return false;
        }

        $this->automations->changeStatus($automationId, AutomationStatus::Paused, (string)__(
            'Paused by %1 on %2.',
            $adminName,
            $this->storeTimezone->format($this->clock->now())
        ));

        return true;
    }

    /**
     * Start running again from the next scheduled time, counted from now; runs that were missed while
     * paused are skipped
     *
     * @return string|null The next run in the store's time, or null when there was nothing to resume
     */
    public function resume(int $automationId): ?string
    {
        $automation = $this->automations->getById($automationId);
        if ($automation === null || $automation->status === AutomationStatus::Active) {
            return null;
        }

        $nextRun = $automation->schedule->nextRunAfter($this->clock->now(), $this->storeTimezone->timezone());
        $this->automations->scheduleNextRun($automationId, $nextRun);
        $this->automations->changeStatus($automationId, AutomationStatus::Active);

        return $this->storeTimezone->format($nextRun);
    }

    /**
     * Run it within a minute, then carry on with the schedule
     */
    public function runNow(int $automationId): bool
    {
        $automation = $this->automations->getById($automationId);
        if ($automation === null || $automation->status !== AutomationStatus::Active) {
            return false;
        }

        $this->automations->scheduleNextRun($automationId, $this->clock->now());

        return true;
    }

    public function delete(int $automationId): bool
    {
        if ($this->automations->getById($automationId) === null) {
            return false;
        }

        $this->automations->delete($automationId);

        return true;
    }
}
