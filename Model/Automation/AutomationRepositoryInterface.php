<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Automation;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\NewAutomation;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Service\Automation\Notification\Notified;

interface AutomationRepositoryInterface
{
    public function create(NewAutomation $automation, \DateTimeImmutable $nextRunAt): int;

    public function getById(int $automationId): ?Automation;

    /**
     * @return list<Automation>
     */
    public function forOwner(int $adminUserId): array;

    /**
     * Active automations whose next run is due, oldest first
     *
     * @return list<Automation>
     */
    public function due(\DateTimeImmutable $now, int $limit): array;

    /**
     * Move the next run forward, but only while it is still the one that was due and the automation is
     * still active. False when another runner already took this run, or an admin paused it meanwhile.
     */
    public function claimRun(int $automationId, \DateTimeImmutable $wasDueAt, \DateTimeImmutable $nextRunAt): bool;

    public function nextRunAt(int $automationId): ?\DateTimeImmutable;

    public function changeStatus(int $automationId, AutomationStatus $status, string $message = ''): void;

    public function scheduleNextRun(int $automationId, \DateTimeImmutable $nextRunAt): void;

    public function recordRun(int $automationId, RunResult $result): void;

    public function delete(int $automationId): void;

    public function startRun(int $automationId): int;

    public function finishRun(int $runId, RunResult $result, Notified $notified): void;
}
