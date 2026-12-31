<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\Job;

use Magento\Backend\Block\Widget\Container as WidgetContainer;
use Magento\Backend\Block\Widget\Context;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Controller\Adminhtml\Jobs\Control;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Service\Job\JobGuard;
use MagoAssistant\Mago\Service\Job\JobHandlerPool;
use MagoAssistant\Mago\Service\Job\JobPermission;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\JobReverter;

/**
 * The buttons of a job's page: back, and the controls that fit the job's current status
 */
class Container extends WidgetContainer
{
    protected $_template = 'MagoAssistant_Mago::flags/container.phtml';

    public function __construct(
        Context $context,
        private readonly JobRepositoryInterface $jobs,
        private readonly JobItemRepositoryInterface $items,
        private readonly JobHandlerPool $handlerPool,
        private readonly JobPermission $jobPermission,
        private readonly JobGuard $jobGuard,
        private readonly JobReverter $jobReverter,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _construct(): void
    {
        parent::_construct();

        $this->buttonList->add('back', [
            'label' => __('Back'),
            'onclick' => sprintf("setLocation('%s')", $this->getUrl('mago/jobs/index')),
            'class' => 'back',
        ]);

        $job = $this->jobs->getById((int)$this->getRequest()->getParam('id'));
        if ($job === null || !$this->_authorization->isAllowed(Control::ADMIN_RESOURCE)) {
            return;
        }

        $counts = $this->items->countByStatus($job->id);
        $pending = ($counts[ItemStatus::Pending->value] ?? 0) + ($counts[ItemStatus::Approved->value] ?? 0);
        $proposals = $counts[ItemStatus::Proposed->value] ?? 0;

        $handler = $this->handlerPool->get($job->type);
        $mayApprove = $handler !== null && $this->jobPermission->mayApprove($job, $handler, $this->_authorization);
        if ($mayApprove && $this->hasProposals($job, $counts)) {
            $this->addControl($job, Control::OPERATION_APPROVE, __('Approve All (%1)', $proposals), 'primary', [
                (string)__('Save the proposed changes?'),
                (string)($proposals === 1 ? __('The proposed change is saved to the product. The old value stays visible on this page.',
                    $proposals) : __('The %1 proposed changes are saved to your products. The old values stay visible on this page.',
                    $proposals)) . $this->continuesWith($job, $counts),
                (string)($proposals === 1 ? __('Save 1 change', $proposals) : __('Save %1 changes', $proposals)),
                (string)__('Not yet'),
            ]);
        }
        if ($job->status->canPause()) {
            $this->addControl($job, Control::OPERATION_PAUSE, __('Pause'), 'action-secondary');
        }
        if ($mayApprove && $job->status->canResume() && !$this->hasProposals($job, $counts)) {
            $this->addControl($job, Control::OPERATION_RESUME, __('Resume'), 'primary');
        }
        if ($mayApprove && $job->status->canResume() && $this->hasProposals($job, $counts) && ($counts[ItemStatus::Pending->value] ?? 0) > 0) {
            $this->addControl($job, Control::OPERATION_RESUME, __('Resume the Other %1', $counts[ItemStatus::Pending->value]), 'action-secondary', [
                (string)__('Continue with the products not done yet?'),
                (string)__('The job goes on with the %1 products it has not done yet. The %2 changes that wait for your approval stay here until you approve or reject them.', $counts[ItemStatus::Pending->value], $proposals)
                    . ($job->aiTokenBudget !== null && $job->aiTokensUsed >= $job->aiTokenBudget ? ' ' . (string)__('This job used its AI budget of %1 tokens; resuming allows the same amount again.', number_format((int)$job->aiTokenBudget)) : ''),
                (string)__('Continue'),
                (string)__('Not yet'),
            ]);
        }
        if ($mayApprove && $this->canRetry($job, $counts)) {
            $this->addControl($job, Control::OPERATION_RETRY, __('Retry Failed Products'), 'action-secondary');
        }
        if ($mayApprove && $this->jobReverter->canRevert($job) && ($counts[ItemStatus::Applied->value] ?? 0) > 0) {
            $applied = $counts[ItemStatus::Applied->value];
            $this->addControl($job, Control::OPERATION_REVERT, __('Undo These Changes'), 'action-secondary', [
                (string)__('Undo the changes of job #%1?', $job->id),
                (string)($applied === 1
                    ? __('Mago makes a new job that puts back the value from before for the product this job changed. Nothing changes until you approve it there. A product that was changed again since is left out.')
                    : __('Mago makes a new job that puts back the values from before for the %1 products this job changed. Nothing changes until you approve them there. Products that were changed again since are left out.', $applied)),
                (string)__('Make the undo job'),
                (string)__('Not now'),
            ]);
        }
        if ($job->status->canCancel() && $proposals > 0) {
            $this->addControl($job, Control::OPERATION_CANCEL, __('Reject the Rest'), 'delete', [
                (string)__('Throw away the changes that wait for approval?'),
                $this->discardMessage($proposals, $pending),
                (string)__('Throw them away'),
                (string)__('Keep them'),
            ]);
        }
        if ($job->status->canCancel() && $proposals === 0) {
            $this->addControl($job, Control::OPERATION_CANCEL, __('Cancel Job'), 'delete', [
                (string)__('Cancel job #%1?', $job->id),
                (string)($pending === 1
                    ? __('The product that is not done yet stays unchanged. Changes already saved stay in place.')
                    : __('The %1 products that are not done yet stay unchanged. Changes already saved stay in place.', $pending)),
                (string)__('Cancel the job'),
                (string)__('Keep the job'),
            ]);
        }
    }

    /**
     * Cancelling a job with proposals throws away work that may have cost AI credits, and it cannot
     * be brought back: the dialog says so instead of only speaking of products that stay unchanged
     */
    private function discardMessage(int $proposals, int $pending): string
    {
        return implode(' ', array_filter([
            (string)($proposals === 1
                ? __('The change that waits for your approval is thrown away and cannot be brought back.')
                : __('The %1 changes that wait for your approval are thrown away and cannot be brought back.', $proposals)),
            $pending === 0 ? '' : (string)($pending === 1
                ? __('The product that is not done yet stays unchanged.')
                : __('The %1 products that are not done yet stay unchanged.', $pending)),
            (string)__('Changes already saved stay in place, and the job stops.'),
        ]));
    }

    /**
     * Approving puts a paused job back in the queue, so it also goes on with what it has not done yet:
     * the dialog says so. Not when a checkpoint (AI budget, too many failures) stops it again right
     * after the approved changes: then only Resume continues it.
     *
     * @param array<string, int> $counts
     */
    private function continuesWith(Job $job, array $counts): string
    {
        $pending = $counts[ItemStatus::Pending->value] ?? 0;
        if ($job->status !== JobStatus::Paused || $pending === 0 || $this->jobGuard->stop($job, $this->afterApproval($counts)) !== null) {
            return '';
        }

        return ' ' . (string)($pending === 1
            ? __('Then the job goes on with the product it has not done yet.')
            : __('Then the job goes on with the %1 products it has not done yet.', $pending));
    }

    /**
     * The counts once the waiting changes are saved, as the job's checkpoints will see them
     *
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function afterApproval(array $counts): array
    {
        $after = $counts;
        $after[ItemStatus::Applied->value] = ($counts[ItemStatus::Applied->value] ?? 0) + ($counts[ItemStatus::Proposed->value] ?? 0)
            + ($counts[ItemStatus::Approved->value] ?? 0);
        unset($after[ItemStatus::Proposed->value], $after[ItemStatus::Approved->value]);

        return $after;
    }

    /**
     * @param array<string, int> $counts
     */
    private function hasProposals(Job $job, array $counts): bool
    {
        return in_array($job->status, [JobStatus::Paused, JobStatus::Queued, JobStatus::Running], true)
            && ($counts[ItemStatus::Proposed->value] ?? 0) > 0;
    }

    /**
     * @param array<string, int> $counts
     */
    private function canRetry(Job $job, array $counts): bool
    {
        return $job->status === JobStatus::Completed && !$job->isAiBudgetSpent() && ($counts[ItemStatus::Failed->value] ?? 0) > 0;
    }

    /**
     * The click is handled by the page's delegated handler for data-mago-job-action, not by an onclick:
     * the page swaps its buttons in place when it refreshes, and Magento's onclick listeners do not
     * survive that
     *
     * @param array{0: string, 1: string, 2: string, 3: string}|null $confirmation title, message, confirm and cancel label
     */
    private function addControl(Job $job, string $operation, \Stringable|string $label, string $class, ?array $confirmation = null): void
    {
        $this->buttonList->add($operation, [
            'label' => $label,
            'data_attribute' => [JobActionButton::DATA_ATTRIBUTE => JobActionButton::options(
                $this->getUrl('mago/jobs/control'),
                ['id' => $job->id, 'operation' => $operation],
                ...($confirmation ?? [])
            )],
            'class' => $class,
        ]);
    }
}
