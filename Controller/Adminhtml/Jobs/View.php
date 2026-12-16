<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Jobs;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\PageFactory;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;

class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::jobs';

    /**
     * Opened from automation emails and admin inbox links, which carry no secret key. It only shows
     * the page; the ACL check above still applies, and every change on it is a POST with a form key.
     *
     * @var string[]
     */
    protected $_publicActions = ['view'];

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly JobRepositoryInterface $jobs
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $job = $this->jobs->getById((int)$this->getRequest()->getParam('id'));
        if ($job === null) {
            $this->messageManager->addErrorMessage((string)__('This job no longer exists.'));

            return $this->resultRedirectFactory->create()->setPath('mago/jobs/index');
        }

        $resultPage = $this->pageFactory->create();
        $resultPage->setActiveMenu('MagoAssistant_Mago::jobs');
        $resultPage->getConfig()->getTitle()->prepend((string)__('Job #%1: %2', $job->id, $job->title));

        return $resultPage;
    }
}
