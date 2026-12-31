<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Lock\LockManagerInterface;
use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationHandlerInterface;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;
use MagoAssistant\Mago\Service\Acl\AdminAccess;
use MagoAssistant\Mago\Service\Acl\PermissionCacheInterface;
use MagoAssistant\Mago\Service\Automation\Notification\AutomationNotifier;
use MagoAssistant\Mago\Service\Automation\Notification\Notified;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Time\MonotonicClockInterface;
use MagoAssistant\Mago\Service\Time\StoreTimezoneInterface;
use Psr\Clock\ClockInterface;

/**
 * Starts the automations that are due, from cron, one at a time. The next run is set before a run
 * starts, so a run that fails is not repeated every minute. Each run is done as the admin who approved
 * the automation; when that admin lost a permission or was deactivated, the automation pauses and the
 * recipients are told.
 */
class AutomationRunner
{
    public const LOCK_NAME = 'mago_automation_runner';

    /** Dispatched after every run, also one that paused the automation. Data: automation, result, notified */
    public const EVENT_RUN_FINISHED = 'mago_automation_run_finished';

    private const MAX_PER_RUN = 20;

    public function __construct(
        private readonly AutomationsConfig $config,
        private readonly LockManagerInterface $lockManager,
        private readonly AutomationRepositoryInterface $automations,
        private readonly AutomationHandlerPool $handlerPool,
        private readonly AdminAccess $adminAccess,
        private readonly ActingAdmin $actingAdmin,
        private readonly AutomationNotifier $notifier,
        private readonly ErrorReporter $errorReporter,
        private readonly ClockInterface $clock,
        private readonly MonotonicClockInterface $monotonicClock,
        private readonly StoreTimezoneInterface $storeTimezone,
        private readonly PermissionCacheInterface $permissionCache,
        private readonly EventManagerInterface $eventManager,
        private readonly int $timeBudgetSeconds = 25
    ) {
    }

    public function run(): void
    {
        if (!$this->config->isEnabled() || !$this->lockManager->lock(self::LOCK_NAME, 0)) {
            return;
        }

        try {
            $deadline = $this->monotonicClock->seconds() + $this->timeBudgetSeconds;
            foreach ($this->automations->due($this->clock->now(), self::MAX_PER_RUN) as $automation) {
                if ($this->monotonicClock->seconds() >= $deadline) {
                    return;
                }
                $this->runOne($automation);
            }
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    private function runOne(Automation $automation): void
    {
        $wasDueAt = $this->automations->nextRunAt($automation->id);
        $nextRunAt = $automation->schedule->nextRunAfter($this->clock->now(), $this->storeTimezone->timezone());
        if ($wasDueAt === null || !$this->automations->claimRun($automation->id, $wasDueAt, $nextRunAt)) {
            return;
        }

        $handler = $this->handlerPool->get($automation->type);
        $denial = $handler === null
            ? (string)__('The part of Mago that runs this automation ("%1") is not available.', $automation->type)
            : $this->freshDenialReason($automation, $handler);
        if ($handler === null || $denial !== null) {
            $this->pause($automation, (string)$denial);

            return;
        }

        $runId = $this->automations->startRun($automation->id);
        $result = $this->execute($handler, $automation);
        $notified = $this->notifier->notify($automation, $result);
        $this->automations->finishRun($runId, $result, $notified);
        $this->automations->recordRun($automation->id, $result);
        $this->announce($automation, $result, $notified);
        if ($result->shouldPause) {
            $this->automations->changeStatus($automation->id, AutomationStatus::Paused, $result->summary);
        }
    }

    /**
     * The owner's permissions as they are now: the process may have run for a while
     */
    private function freshDenialReason(Automation $automation, AutomationHandlerInterface $handler): ?string
    {
        $this->permissionCache->forget();

        return $this->adminAccess->denialReason($automation->adminUserId, $handler->getRequiredAclResources($automation->definition));
    }

    private function execute(AutomationHandlerInterface $handler, Automation $automation): RunResult
    {
        try {
            return $this->actingAdmin->runAs($automation->adminUserId, fn (): RunResult => $handler->run($automation));
        } catch (\Throwable $exception) {
            $message = $this->errorReporter->reportToolFailure('AutomationRunner', $exception);

            return new RunResult(
                RunStatus::Failed,
                (string)__('The run failed: %1', $message),
                (string)__('%1: the run failed', $automation->name),
                (string)__('The automation "%1" could not run: %2 It runs again at its next scheduled time.', $automation->name, $message)
            );
        }
    }

    private function pause(Automation $automation, string $reason): void
    {
        $this->automations->changeStatus($automation->id, AutomationStatus::Paused, $reason);
        $result = new RunResult(
            RunStatus::NeedsAttention,
            $reason,
            (string)__('%1 is paused', $automation->name),
            (string)__(
                'The automation "%1" is paused and will not run until an admin resumes it. Reason: %2',
                $automation->name,
                $reason
            )
        );
        $runId = $this->automations->startRun($automation->id);
        $notified = $this->notifier->notify($automation, $result);
        $this->automations->finishRun($runId, $result, $notified);
        $this->automations->recordRun($automation->id, $result);
        $this->announce($automation, $result, $notified);
    }

    /**
     * Tell other modules a run is done, e.g. to post it in a team chat. Data: automation, result, notified.
     */
    private function announce(Automation $automation, RunResult $result, Notified $notified): void
    {
        $this->eventManager->dispatch(self::EVENT_RUN_FINISHED, ['automation' => $automation, 'result' => $result, 'notified' => $notified]);
    }
}
