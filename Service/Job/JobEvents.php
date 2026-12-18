<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use Magento\Framework\Event\ManagerInterface;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;

/**
 * Magento events for what happens to background jobs, so other modules can act on them (post to
 * Slack, log to an ERP) without changing Mago. Observers get the job as it is after the change.
 *
 * @api
 */
class JobEvents
{
    /** A job was stored. Data: job */
    public const CREATED = 'mago_job_created';

    /** A job's status changed, e.g. to completed, failed or cancelled. Data: job, previous_status (null when unknown) */
    public const STATUS_CHANGED = 'mago_job_status_changed';

    /** A job stopped to wait for an admin to approve its changes. Data: job, proposals (how many wait) */
    public const AWAITS_APPROVAL = 'mago_job_awaits_approval';

    public function __construct(
        private readonly ManagerInterface $eventManager
    ) {
    }

    public function created(Job $job): void
    {
        $this->eventManager->dispatch(self::CREATED, ['job' => $job]);
    }

    public function statusChanged(Job $job, ?JobStatus $previousStatus): void
    {
        $this->eventManager->dispatch(self::STATUS_CHANGED, ['job' => $job, 'previous_status' => $previousStatus]);
    }

    public function awaitsApproval(Job $job, int $proposals): void
    {
        $this->eventManager->dispatch(self::AWAITS_APPROVAL, ['job' => $job, 'proposals' => $proposals]);
    }
}
