<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * The automation table as a resource model, only because a UI grid collection needs a concrete one
 */
class Automation extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init('mago_automation', 'entity_id');
    }
}
