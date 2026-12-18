<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Api\PanelConfigProviderInterface;
use MagoAssistant\Mago\Controller\Adminhtml\Jobs\Progress;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Model\Job\Processes;

/**
 * Lets the chat show a live card for a job an answer links to, for admins who may see jobs
 */
class JobPanelConfig implements PanelConfigProviderInterface
{
    public function __construct(
        private readonly JobsConfig $jobsConfig,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $backendUrl,
        private readonly Processes $processes
    ) {
    }

    public function getConfig(): array
    {
        $isAvailable = $this->jobsConfig->isEnabled() && $this->authorization->isAllowed(Progress::ADMIN_RESOURCE);

        return [
            'jobProgressUrl' => $isAvailable ? $this->backendUrl->getUrl('mago/jobs/progress') : '',
            'processesUrl' => $isAvailable ? $this->backendUrl->getUrl('mago/processes/index') : '',
            'processesBadge' => $isAvailable ? $this->processes->badge() : 0,
        ];
    }
}
