<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use Magento\Framework\App\ResourceConnection;

/**
 * The parts of a job its page shows next to the job itself: who approved it and when it ran
 */
class JobDetails
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array{approved_by: string, created_at: ?string, started_at: ?string, finished_at: ?string}
     */
    public function forJob(int $jobId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from(['j' => $this->resourceConnection->getTableName('mago_job')], ['created_at', 'started_at', 'finished_at'])
                ->joinLeft(
                    ['u' => $this->resourceConnection->getTableName('admin_user')],
                    'u.user_id = j.admin_user_id',
                    ['approved_by' => 'u.username']
                )
                ->where('j.entity_id = ?', $jobId)
        );

        return [
            'approved_by' => (string)($row['approved_by'] ?? ''),
            'created_at' => $row['created_at'] ?? null,
            'started_at' => $row['started_at'] ?? null,
            'finished_at' => $row['finished_at'] ?? null,
        ];
    }
}
