<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Jobs;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use MagoAssistant\Mago\Service\Job\JobCard;

/**
 * The progress of one job as JSON, for the live job card in the chat panel
 */
class Progress extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::jobs';

    private const NOT_FOUND = 404;

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly JobCard $jobCard
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $card = $this->jobCard->forJob((int)$this->getRequest()->getParam('id'));
        $result = $this->jsonFactory->create();

        return $card === null ? $result->setHttpResponseCode(self::NOT_FOUND)->setData([]) : $result->setData($card);
    }
}
