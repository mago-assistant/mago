<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml\ChangeLog;

use Magento\Backend\Block\Template;

/**
 * The note above a Change Log that shows one job only, with the way back to every change
 */
class JobFilter extends Template
{
    public function getJobId(): int
    {
        return (int)$this->getRequest()->getParam('job_id');
    }

    public function getJobUrl(): string
    {
        return $this->getUrl('mago/jobs/view', ['id' => $this->getJobId()]);
    }

    public function getAllChangesUrl(): string
    {
        return $this->getUrl('mago/changelog/index');
    }
}
