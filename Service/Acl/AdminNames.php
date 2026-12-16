<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Acl;

use Magento\Framework\App\ResourceConnection;

class AdminNames
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function username(int $adminUserId): string
    {
        $connection = $this->resourceConnection->getConnection();

        return (string)$connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('admin_user'), ['username'])
                ->where('user_id = ?', $adminUserId)
        );
    }
}
