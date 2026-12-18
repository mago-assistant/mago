<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\DataFile;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;

class DataFileRepository implements DataFileRepositoryInterface
{
    private const TABLE = 'mago_data_file';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Json $json
    ) {
    }

    public function save(int $adminUserId, string $fileName, array $columns, array $rows): DataFile
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insert($this->table(), [
            'admin_user_id' => $adminUserId,
            'file_name' => mb_substr($fileName, 0, 255),
            'columns' => $this->json->serialize($columns),
            'row_count' => count($rows),
            'rows' => $this->json->serialize($rows),
        ]);

        return new DataFile((int)$connection->lastInsertId($this->table()), $adminUserId, $fileName, $columns, $rows);
    }

    public function getForAdmin(int $fileId, int $adminUserId): ?DataFile
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->table())
                ->where('entity_id = ?', $fileId)
                ->where('admin_user_id = ?', $adminUserId)
        );
        if (!$row) {
            return null;
        }

        $columns = $this->json->unserialize((string)$row['columns']);
        $rows = $this->json->unserialize((string)$row['rows']);

        return new DataFile(
            (int)$row['entity_id'],
            (int)$row['admin_user_id'],
            (string)$row['file_name'],
            is_array($columns) ? array_values(array_map('strval', $columns)) : [],
            is_array($rows) ? array_values(array_filter($rows, 'is_array')) : []
        );
    }

    public function deleteOlderThan(\DateTimeImmutable $cutoff): int
    {
        return $this->resourceConnection->getConnection()->delete(
            $this->table(),
            ['created_at < ?' => $cutoff->format('Y-m-d H:i:s')]
        );
    }

    private function table(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
