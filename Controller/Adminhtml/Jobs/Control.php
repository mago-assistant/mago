<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Jobs;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Phrase;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Service\Job\JobControl;
use MagoAssistant\Mago\Service\Job\JobHandlerPool;
use MagoAssistant\Mago\Service\Job\JobPermission;
use MagoAssistant\Mago\Service\Job\JobRejectedException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\JobReverter;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProposalEditor;

/**
 * Pause, resume, cancel or retry a job from its page. POST only, with the form key.
 */
class Control extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::jobs_manage';

    public const OPERATION_PAUSE = 'pause';
    public const OPERATION_RESUME = 'resume';
    public const OPERATION_CANCEL = 'cancel';
    public const OPERATION_RETRY = 'retry';
    public const OPERATION_RETRY_ITEM = 'retry_item';
    public const OPERATION_APPROVE = 'approve';
    public const OPERATION_REJECT = 'reject';
    public const OPERATION_APPROVE_ITEM = 'approve_item';
    public const OPERATION_UNDO_REJECT = 'undo_reject';
    public const OPERATION_CHECKED = 'checked';
    public const OPERATION_EDIT_ITEM = 'edit_item';
    public const OPERATION_REVERT = 'revert';

    /** With an edit: approve the edited text right away, so the admin does not need a second click */
    public const AND_APPROVE = 'and_approve';

    public function __construct(
        Context $context,
        private readonly JobControl $jobControl,
        private readonly JobRepositoryInterface $jobs,
        private readonly JsonFactory $jsonFactory,
        private readonly JobHandlerPool $handlerPool,
        private readonly JobPermission $jobPermission,
        private readonly ProposalEditor $proposalEditor,
        private readonly JobReverter $jobReverter
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $jobId = (int)$this->getRequest()->getParam('id');
        $itemId = (int)$this->getRequest()->getParam('item_id');
        $operation = (string)$this->getRequest()->getParam('operation');

        if ($this->isApproval($operation) && !$this->mayApprove($jobId)) {
            return $this->refuse($jobId, (string)__('Approving saves these changes, so it needs the same permissions as making them yourself. Ask an admin who has them.'));
        }
        if ($operation === self::OPERATION_EDIT_ITEM) {
            return $this->edit($jobId, $itemId);
        }
        if ($operation === self::OPERATION_REVERT) {
            return $this->revert($jobId);
        }

        $success = $this->apply($jobId, $itemId, $operation);
        if ($this->getRequest()->isAjax()) {
            return $this->jsonFactory->create()->setData(
                $success === null ? ['success' => false, 'message' => $this->failure($jobId)] : ['success' => true, 'message' => $success]
            );
        }

        $this->report($jobId, $success);

        return $this->resultRedirectFactory->create()->setPath('mago/jobs/view', ['id' => $jobId]);
    }

    private function apply(int $jobId, int $itemId, string $operation): ?string
    {
        return match ($operation) {
            self::OPERATION_PAUSE => $this->pauseMessage($jobId),
            self::OPERATION_RESUME => $this->jobControl->resume($jobId)
                ? (string)__('The job continues in a moment.')
                : null,
            self::OPERATION_CANCEL => $this->jobControl->cancel($jobId)
                ? (string)__('The job is cancelled. Changes already saved stay in place.')
                : null,
            self::OPERATION_RETRY_ITEM => $this->successMessage(
                $this->jobControl->retryItem($jobId, $itemId),
                __('The product is tried again in a moment.')
            ),
            self::OPERATION_RETRY => $this->countMessage(
                $this->jobControl->retryFailed($jobId),
                __('1 failed product is tried again in a moment.'),
                __('%1 failed products are tried again in a moment.')
            ),
            self::OPERATION_APPROVE => $this->countMessage(
                $this->jobControl->approveProposals($jobId),
                __('1 change is approved and saved in a moment.'),
                __('%1 changes are approved and saved in a moment.')
            ),
            self::OPERATION_APPROVE_ITEM => $this->successMessage(
                $this->jobControl->approveProposal($jobId, $itemId, $this->adminName()),
                __('The change is approved and saved in a moment. The other proposals still wait for you.')
            ),
            self::OPERATION_UNDO_REJECT => $this->successMessage(
                $this->jobControl->undoRejection($jobId, $itemId),
                __('The change waits for your approval again.')
            ),
            self::OPERATION_REJECT => $this->successMessage(
                $this->jobControl->rejectProposal($jobId, $itemId, $this->adminName()),
                __('The change is rejected and will not be saved.')
            ),
            self::OPERATION_CHECKED => $this->successMessage(
                $this->jobControl->markChecked($jobId, $itemId, $this->adminName()),
                __('The product is marked as checked.')
            ),
            default => null,
        };
    }

    /**
     * A job that was already running finishes the product it is on; one that had not started changes nothing
     */
    private function pauseMessage(int $jobId): ?string
    {
        $wasRunning = $this->jobs->getById($jobId)?->status === JobStatus::Running;
        if (!$this->jobControl->pause($jobId)) {
            return null;
        }

        return $wasRunning
            ? (string)__('The job is paused. The product being changed right now is still finished.')
            : (string)__('The job is paused before it started. Nothing was changed.');
    }

    private function successMessage(bool $isDone, Phrase $message): ?string
    {
        return $isDone ? (string)$message : null;
    }

    private function adminName(): string
    {
        return (string)$this->_auth->getUser()->getUserName();
    }

    /**
     * @param Phrase $many Written with %1 for the count, which is filled in here
     */
    private function countMessage(int $count, Phrase $one, Phrase $many): ?string
    {
        return match ($count) {
            0 => null,
            1 => (string)$one,
            default => (string)new Phrase($many->getText(), [$count]),
        };
    }

    private function report(int $jobId, ?string $success): void
    {
        if ($success !== null) {
            $this->messageManager->addSuccessMessage($success);

            return;
        }

        $this->messageManager->addErrorMessage($this->failure($jobId));
    }

    /**
     * Editing decides what is saved on approval, so it needs the same permissions as approving.
     * Resuming and retrying let a job write again as the admin who approved it, past a check point
     * or a spent AI budget, so they count as approving too.
     */
    private function isApproval(string $operation): bool
    {
        return in_array(
            $operation,
            [
                self::OPERATION_APPROVE, self::OPERATION_APPROVE_ITEM, self::OPERATION_EDIT_ITEM, self::OPERATION_REVERT,
                self::OPERATION_RESUME, self::OPERATION_RETRY, self::OPERATION_RETRY_ITEM,
            ],
            true
        );
    }

    /**
     * Opens the new job, where the admin reviews what goes back
     */
    private function revert(int $jobId): ResultInterface
    {
        $job = $this->jobs->getById($jobId);
        if ($job === null) {
            return $this->refuse($jobId, $this->failure($jobId));
        }

        $openUndoJobId = $this->jobReverter->openUndoJob($job);
        if ($openUndoJobId !== null) {
            $this->messageManager->addNoticeMessage((string)__('Job #%1 already undoes these changes. Review and approve it here.', $openUndoJobId));

            return $this->resultRedirectFactory->create()->setPath('mago/jobs/view', ['id' => $openUndoJobId]);
        }

        try {
            $undoJobId = $this->jobReverter->revert($job, (int)$this->_auth->getUser()->getId());
        } catch (BulkUpdateException | JobRejectedException $exception) {
            return $this->refuse($jobId, $exception->getMessage());
        }

        $this->messageManager->addSuccessMessage((string)__('The undo job is made. Nothing changes until you approve what goes back.'));

        return $this->resultRedirectFactory->create()->setPath('mago/jobs/view', ['id' => $undoJobId]);
    }

    private function edit(int $jobId, int $itemId): ResultInterface
    {
        $job = $this->jobs->getById($jobId);
        if ($job === null) {
            return $this->refuse($jobId, $this->failure($jobId));
        }

        try {
            $this->proposalEditor->edit($job, $itemId, (string)$this->getRequest()->getParam('text'), $this->adminName());
        } catch (BulkUpdateException $exception) {
            return $this->refuse($jobId, $exception->getMessage());
        }
        if ($this->getRequest()->getParam(self::AND_APPROVE) === '1' && $this->jobControl->approveProposal($jobId, $itemId, $this->adminName())) {
            return $this->jsonFactory->create()->setData([
                'success' => true,
                'message' => (string)__('Your text is approved and written to the product in a moment.'),
            ]);
        }

        return $this->jsonFactory->create()->setData([
            'success' => true,
            'message' => (string)__('Your text is saved as the proposal. It is written to the product once approved.'),
        ]);
    }

    private function mayApprove(int $jobId): bool
    {
        $job = $this->jobs->getById($jobId);
        $handler = $job === null ? null : $this->handlerPool->get($job->type);

        return $job !== null && $handler !== null && $this->jobPermission->mayApprove($job, $handler, $this->_authorization);
    }

    private function refuse(int $jobId, string $message): ResultInterface
    {
        if ($this->getRequest()->isAjax()) {
            return $this->jsonFactory->create()->setData(['success' => false, 'message' => $message]);
        }
        $this->messageManager->addErrorMessage($message);

        return $this->resultRedirectFactory->create()->setPath('mago/jobs/view', ['id' => $jobId]);
    }

    private function failure(int $jobId): string
    {
        $status = $this->jobs->getById($jobId)?->status;

        return $status === null
            ? (string)__('This job no longer exists.')
            : (string)__('Nothing was done: the job is %1 now. Reload the page to see its current state.', strtolower($status->label()));
    }
}
