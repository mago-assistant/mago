<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use Magento\Backend\Model\UrlInterface;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;

/**
 * What the job card in the chat shows: how far the job got and the one thing to do next, if any
 */
class JobCard
{
    public function __construct(
        private readonly JobRepositoryInterface $jobs,
        private readonly JobItemRepositoryInterface $items,
        private readonly UrlInterface $backendUrl
    ) {
    }

    /**
     * @return array{id: int, title: string, status: string, status_label: string, text: string, message: string,
     *     percentage: int, prepared_percentage: int, is_moving: bool, url: string, action: string}|null
     */
    public function forJob(int $jobId): ?array
    {
        $job = $this->jobs->getById($jobId);
        if ($job === null) {
            return null;
        }

        $progress = JobProgress::of($job->status, $this->items->countByStatus($jobId));

        return [
            'id' => $job->id,
            'title' => $job->title,
            'status' => $progress->displayStatus->code,
            'status_label' => $progress->displayStatus->label,
            'text' => $progress->text(),
            'message' => $progress->isWaitingForApproval() ? '' : $job->statusMessage,
            'percentage' => $progress->percentage(),
            'prepared_percentage' => $progress->preparedPercentage(),
            'is_moving' => $progress->isMoving(),
            'url' => $this->backendUrl->getUrl('mago/jobs/view', ['id' => $job->id]),
            'action' => $this->action($job, $progress),
        ];
    }

    /**
     * The button the card shows: what the admin has to do now, or how to see the result
     */
    private function action(Job $job, JobProgress $progress): string
    {
        $proposals = $progress->count(ItemStatus::Proposed);

        return match (true) {
            $progress->isWaitingForApproval() => (string)($proposals === 1 ? __('Review and approve 1 change', $proposals) : __('Review and approve %1 changes', $proposals)),
            $job->status === JobStatus::Paused => (string)__('Check the results and resume'),
            $progress->displayStatus->needsAttention => (string)__('See what went wrong'),
            $progress->isMoving(), $job->status === JobStatus::Scheduled => (string)__('Open the job'),
            default => (string)__('See the changes'),
        };
    }
}
