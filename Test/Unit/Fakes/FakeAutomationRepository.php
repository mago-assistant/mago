<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\NewAutomation;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Service\Automation\Notification\Notified;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;

/**
 * Automations and their runs in memory
 */
final class FakeAutomationRepository implements AutomationRepositoryInterface
{
    /** @var array<int, Automation> */
    private array $automations = [];

    /** @var array<int, \DateTimeImmutable> */
    private array $nextRuns = [];

    /** @var array<int, array{automation: int, result: ?RunResult, notified: int, notified_to?: string}> */
    private array $runs = [];

    public function create(NewAutomation $automation, \DateTimeImmutable $nextRunAt): int
    {
        $id = count($this->automations) + 1;
        $this->automations[$id] = new Automation(
            $id,
            $automation->adminUserId,
            $automation->name,
            $automation->type,
            $automation->definition,
            $automation->schedule,
            $automation->recipients,
            [],
            AutomationStatus::Active,
            ''
        );
        $this->nextRuns[$id] = $nextRunAt;

        return $id;
    }

    public function getById(int $automationId): ?Automation
    {
        return $this->automations[$automationId] ?? null;
    }

    public function forOwner(int $adminUserId): array
    {
        return array_values(array_filter($this->automations, static fn (Automation $a): bool => $a->adminUserId === $adminUserId));
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        return array_slice(array_values(array_filter(
            $this->automations,
            fn (Automation $a): bool => $a->status === AutomationStatus::Active && $this->nextRuns[$a->id] <= $now
        )), 0, $limit);
    }

    public function claimRun(int $automationId, \DateTimeImmutable $wasDueAt, \DateTimeImmutable $nextRunAt): bool
    {
        if (($this->nextRuns[$automationId] ?? null) != $wasDueAt || $this->automations[$automationId]->status !== AutomationStatus::Active) {
            return false;
        }
        $this->nextRuns[$automationId] = $nextRunAt;

        return true;
    }

    public function nextRunAt(int $automationId): ?\DateTimeImmutable
    {
        return $this->nextRuns[$automationId] ?? null;
    }

    public function changeStatus(int $automationId, AutomationStatus $status, string $message = ''): void
    {
        $a = $this->automations[$automationId];
        $this->automations[$automationId] = new Automation($a->id, $a->adminUserId, $a->name, $a->type, $a->definition, $a->schedule, $a->recipients, $a->state, $status, $message);
    }

    public function scheduleNextRun(int $automationId, \DateTimeImmutable $nextRunAt): void
    {
        $this->nextRuns[$automationId] = $nextRunAt;
    }

    public function recordRun(int $automationId, RunResult $result): void
    {
        if ($result->state === null) {
            return;
        }
        $a = $this->automations[$automationId];
        $this->automations[$automationId] = new Automation($a->id, $a->adminUserId, $a->name, $a->type, $a->definition, $a->schedule, $a->recipients, $result->state, $a->status, $a->statusMessage);
    }

    public function delete(int $automationId): void
    {
        unset($this->automations[$automationId], $this->nextRuns[$automationId]);
    }

    public function startRun(int $automationId): int
    {
        $runId = count($this->runs) + 1;
        $this->runs[$runId] = ['automation' => $automationId, 'result' => null, 'notified' => 0];

        return $runId;
    }

    public function finishRun(int $runId, RunResult $result, Notified $notified): void
    {
        $this->runs[$runId]['result'] = $result;
        $this->runs[$runId]['notified'] = $notified->count();
        $this->runs[$runId]['notified_to'] = $notified->describe();
    }

    /**
     * @return list<array{automation: int, result: ?RunResult, notified: int, notified_to?: string}>
     */
    public function runs(): array
    {
        return array_values($this->runs);
    }
}
