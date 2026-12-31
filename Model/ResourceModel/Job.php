<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * The job table as a resource model, only because a UI grid collection needs a concrete one
 */
class Job extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init('mago_job', 'entity_id');
    }
}
