<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;

/**
 * Finds an undo job by the job it undoes, which its definition names
 */
class UndoJobs implements UndoJobsInterface
{
    private const JOB_TABLE = 'mago_job';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function openUndoJobOf(int $jobId): ?int
    {
        $connection = $this->resourceConnection->getConnection();
        $found = $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::JOB_TABLE), ['entity_id'])
                ->where('type = ?', ProductUpdateJobHandler::TYPE)
                ->where('status IN (?)', array_values(array_map(
                    static fn (JobStatus $status): string => $status->value,
                    array_filter(JobStatus::cases(), static fn (JobStatus $status): bool => !$status->isFinished())
                )))
                ->where(sprintf("JSON_EXTRACT(definition, '$.%s') = ?", ProductUpdateJobHandler::REVERT_OF), $jobId)
                ->order('entity_id DESC')
                ->limit(1)
        );

        return $found === false ? null : (int)$found;
    }
}
