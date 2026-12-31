<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * The change log table as a resource model, only because a UI grid collection needs a concrete one
 */
class ChangeLog extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init('mago_change_log', 'entity_id');
    }
}
