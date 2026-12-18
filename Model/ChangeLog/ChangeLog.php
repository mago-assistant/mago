<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\ChangeLog;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobItem;

class ChangeLog implements ChangeLogInterface
{
    public const SOURCE_JOB = 'job';

    private const TABLE = 'mago_change_log';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Json $json
    ) {
    }

    public function recordJobItem(Job $job, JobItem $item, ItemOutcome $outcome): void
    {
        $this->resourceConnection->getConnection()->insert(
            $this->resourceConnection->getTableName(self::TABLE),
            [
                'source' => self::SOURCE_JOB,
                'admin_user_id' => $job->adminUserId,
                'conversation_id' => $job->conversationId,
                'job_id' => $job->id,
                'job_item_id' => $item->id,
                'entity_type' => $item->entityType,
                'entity_ref' => $item->entityRef,
                'entity_label' => $item->label === '' ? null : mb_substr($item->label, 0, 255),
                'store_id' => $outcome->storeId,
                'status' => $outcome->status->value,
                'message' => $outcome->message === '' ? null : mb_substr($outcome->message, 0, 2000),
                'changes' => $outcome->changes === [] ? null : $this->json->serialize(
                    array_map(static fn (FieldChange $change): array => $change->toArray(), $outcome->changes)
                ),
            ]
        );
    }
}
