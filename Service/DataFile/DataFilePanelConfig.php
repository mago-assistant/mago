<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\DataFile;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Api\PanelConfigProviderInterface;
use MagoAssistant\Mago\Controller\Adminhtml\Chat\UploadData;
use MagoAssistant\Mago\Model\Config\JobsConfig;

/**
 * Shows the "Attach CSV" button in the chat when background jobs are on and the admin may write
 */
class DataFilePanelConfig implements PanelConfigProviderInterface
{
    public function __construct(
        private readonly JobsConfig $jobsConfig,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $backendUrl
    ) {
    }

    public function getConfig(): array
    {
        $isAvailable = $this->jobsConfig->isEnabled() && $this->authorization->isAllowed(UploadData::ADMIN_RESOURCE);

        return [
            'dataFileUploadUrl' => $isAvailable ? $this->backendUrl->getUrl('mago/chat/uploadData') : '',
            'dataFileMaxBytes' => CsvParser::MAX_BYTES,
        ];
    }
}
