<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ChangeLog;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemStatus;

/**
 * Reads the saved changes of a job from the Change Log. An item that was retried can have more than
 * one entry; the last one is what the product holds now.
 */
class AppliedChanges implements AppliedChangesInterface
{
    private const TABLE = 'mago_change_log';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Json $json
    ) {
    }

    public function forJob(int $jobId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::TABLE), ['job_item_id', 'entity_ref', 'entity_label', 'store_id', 'changes'])
                ->where('job_id = ?', $jobId)
                ->where('status = ?', ItemStatus::Applied->value)
                ->where('changes IS NOT NULL')
                ->order('entity_id ASC')
        );
        $lastPerItem = array_column($rows, null, 'job_item_id');

        return array_values(array_map($this->toAppliedChange(...), $lastPerItem));
    }

    /**
     * @param array<string, ?string> $row
     */
    private function toAppliedChange(array $row): AppliedChange
    {
        $changes = $this->json->unserialize((string)$row['changes']);

        return new AppliedChange(
            (string)$row['entity_ref'],
            (string)($row['entity_label'] ?? ''),
            (int)($row['store_id'] ?? 0),
            array_values(array_map(
                FieldChange::fromArray(...),
                array_filter(is_array($changes) ? $changes : [], 'is_array')
            ))
        );
    }
}
