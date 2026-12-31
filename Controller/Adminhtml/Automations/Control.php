<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Automations;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use MagoAssistant\Mago\Service\Automation\AutomationControl;

/**
 * Pause, resume, run now or delete an automation from its page. POST only, with the form key.
 */
class Control extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::automations_manage';

    public const OPERATION_PAUSE = 'pause';
    public const OPERATION_RESUME = 'resume';
    public const OPERATION_RUN_NOW = 'run_now';
    public const OPERATION_DELETE = 'delete';

    public function __construct(
        Context $context,
        private readonly AutomationControl $automationControl
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $automationId = (int)$this->getRequest()->getParam('id');
        $operation = (string)$this->getRequest()->getParam('operation');
        $message = $this->apply($automationId, $operation);

        if ($message === null) {
            $this->messageManager->addErrorMessage((string)__('Nothing was done: the automation changed in the meantime. Reload the page to see its current state.'));
        } else {
            $this->messageManager->addSuccessMessage($message);
        }

        return $operation === self::OPERATION_DELETE && $message !== null
            ? $this->resultRedirectFactory->create()->setPath('mago/automations/index')
            : $this->resultRedirectFactory->create()->setPath('mago/automations/view', ['id' => $automationId]);
    }

    private function apply(int $automationId, string $operation): ?string
    {
        return match ($operation) {
            self::OPERATION_PAUSE => $this->automationControl->pause($automationId, (string)$this->_auth->getUser()->getUserName())
                ? (string)__('The automation is paused. It does not run until you resume it.')
                : null,
            self::OPERATION_RESUME => $this->resumeMessage($this->automationControl->resume($automationId)),
            self::OPERATION_RUN_NOW => $this->automationControl->runNow($automationId)
                ? (string)__('The automation runs as soon as Magento cron picks it up, usually within a minute. This page updates by itself.')
                : null,
            self::OPERATION_DELETE => $this->automationControl->delete($automationId)
                ? (string)__('The automation is deleted. Conversations and jobs it created are kept.')
                : null,
            default => null,
        };
    }

    private function resumeMessage(?string $nextRun): ?string
    {
        return $nextRun === null ? null : (string)__('The automation is running again. Next run: %1.', $nextRun);
    }
}
