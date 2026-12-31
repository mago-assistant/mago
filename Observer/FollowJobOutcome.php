<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Automation\RunOutcomes;

/**
 * When a job an automation's run waited on is done, cancelled or failed, the run says so
 */
class FollowJobOutcome implements ObserverInterface
{
    public function __construct(
        private readonly RunOutcomes $runOutcomes
    ) {
    }

    public function execute(Observer $observer): void
    {
        $job = $observer->getData('job');
        if (!$job instanceof Job) {
            return;
        }

        match ($job->status) {
            JobStatus::Completed => $this->runOutcomes->followJob($job->id, RunStatus::Succeeded, (string)__('Approved and saved in job #%1.', $job->id)),
            JobStatus::Cancelled => $this->runOutcomes->followJob($job->id, RunStatus::NothingToDo, (string)__('Job #%1 was cancelled; nothing more was changed.', $job->id)),
            JobStatus::Failed => $this->runOutcomes->followJob($job->id, RunStatus::Failed, (string)__('Job #%1 failed.', $job->id)),
            default => null,
        };
    }
}
