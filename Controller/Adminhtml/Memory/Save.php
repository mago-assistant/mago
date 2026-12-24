<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Memory;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use MagoAssistant\Mago\Service\Memory\AdminMemory;
use MagoAssistant\Mago\Service\Memory\InvalidPreferenceException;

/**
 * Switches memory on or off, edits or forgets a saved value, or clears them all, always for the signed-in
 * admin: the owner comes from the session, never from the request. An edit is validated like a save from the
 * chat.
 */
class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::assistant_read';

    public function __construct(
        Context $context,
        private readonly AdminMemory $adminMemory
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $adminUserId = (int)$this->_auth->getUser()->getId();
        $key = (string)$this->getRequest()->getParam('preference', '');

        try {
            match ((string)$this->getRequest()->getParam('do', '')) {
                'enable' => $this->adminMemory->setEnabled($adminUserId, true),
                'disable' => $this->adminMemory->setEnabled($adminUserId, false),
                'update' => $this->adminMemory->save($adminUserId, $key, $this->getRequest()->getParam('value')),
                'forget' => $this->adminMemory->forget($adminUserId, $key),
                'clear' => $this->adminMemory->clear($adminUserId),
                default => throw new InvalidPreferenceException(__('Unknown memory action.')),
            };
            $this->messageManager->addSuccessMessage(__('Your memory is updated.'));
        } catch (InvalidPreferenceException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        }

        return $this->resultRedirectFactory->create()->setPath('mago/memory/index');
    }
}
