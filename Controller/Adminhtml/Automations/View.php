<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Automations;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\PageFactory;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;

class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::automations';

    /**
     * Opened from email and admin inbox links, which carry no secret key. It only shows the page; the
     * ACL check above still applies.
     *
     * @var string[]
     */
    protected $_publicActions = ['view'];

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly AutomationRepositoryInterface $automations
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $automation = $this->automations->getById((int)$this->getRequest()->getParam('id'));
        if ($automation === null) {
            $this->messageManager->addErrorMessage((string)__('This automation no longer exists.'));

            return $this->resultRedirectFactory->create()->setPath('mago/automations/index');
        }

        $resultPage = $this->pageFactory->create();
        $resultPage->setActiveMenu('MagoAssistant_Mago::automations');
        $resultPage->getConfig()->getTitle()->prepend((string)__('Automation: %1', $automation->name));

        return $resultPage;
    }
}
