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
use MagoAssistant\Mago\Service\Memory\StaleMemoryException;

/**
 * Switches memory on or off, edits or forgets a saved value, or clears them all, always for the signed-in
 * admin: the owner comes from the session, never from the request. An edit is validated like a save from the
 * chat, and like a save card it carries the memory version the page was shown with, so a page left open in
 * another tab cannot undo a change made since.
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
        $version = (int)$this->getRequest()->getParam('version', -1);

        try {
            match ((string)$this->getRequest()->getParam('do', '')) {
                'enable' => $this->adminMemory->setEnabled($adminUserId, true, $version),
                'disable' => $this->adminMemory->setEnabled($adminUserId, false, $version),
                'update' => $this->adminMemory->save(
                    $adminUserId,
                    $key,
                    $this->getRequest()->getParam('value'),
                    $version
                ),
                'forget' => $this->adminMemory->forget($adminUserId, $key, $version),
                'clear' => $this->adminMemory->clear($adminUserId, $version),
                default => throw new InvalidPreferenceException(__('Unknown memory action.')),
            };
            $this->messageManager->addSuccessMessage(__('Your memory is updated.'));
        } catch (InvalidPreferenceException | StaleMemoryException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        }

        return $this->resultRedirectFactory->create()->setPath('mago/memory/index');
    }
}
