<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

use Magento\Framework\App\ResourceConnection;

class AdminDirectory implements AdminDirectoryInterface
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function activeById(int $adminUserId): ?array
    {
        return $this->activeAdmin('user_id = ?', $adminUserId);
    }

    public function activeByEmail(string $email): ?array
    {
        return $this->activeAdmin('LOWER(email) = ?', strtolower($email));
    }

    /**
     * @return array{user_id: string, email: string, firstname: string, lastname: string}|null
     */
    private function activeAdmin(string $condition, int|string $value): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->resourceConnection->getTableName('admin_user'), ['user_id', 'email', 'firstname', 'lastname'])
                ->where($condition, $value)
                ->where('is_active = 1')
                ->limit(1)
        );

        return is_array($row) ? [
            'user_id' => (string)$row['user_id'],
            'email' => (string)$row['email'],
            'firstname' => (string)$row['firstname'],
            'lastname' => (string)$row['lastname'],
        ] : null;
    }
}
