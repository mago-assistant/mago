<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Processes;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use MagoAssistant\Mago\Model\Job\Processes;
use MagoAssistant\Mago\Model\Config\JobsConfig;

/**
 * The chat panel's Processes view: what waits, runs, is planned and finished today
 */
class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::jobs';
    private const ACL_AUTOMATIONS = 'MagoAssistant_Mago::automations';

    public const BADGE_PARAM = 'badge';

    private const NOT_FOUND = 404;

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly Processes $processes,
        private readonly JobsConfig $jobsConfig
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $result = $this->jsonFactory->create();
        if (!$this->jobsConfig->isEnabled()) {
            return $result->setHttpResponseCode(self::NOT_FOUND)->setData([]);
        }
        if ($this->getRequest()->getParam(self::BADGE_PARAM) !== null) {
            return $result->setData(['badge' => $this->processes->badge()]);
        }

        return $result->setData($this->processes->overview($this->_authorization->isAllowed(self::ACL_AUTOMATIONS)));
    }
}
