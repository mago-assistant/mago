<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use MagoAssistant\Mago\Api\Job\JobStatus;

/**
 * A job counts as touched when anything about it changed: a decision on a proposal, a status, its
 * counters. The age is compared in the database, so the clock and time zone of PHP do not matter.
 */
class WaitingJobs implements WaitingJobsInterface
{
    private const JOB_TABLE = 'mago_job';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function untouchedFor(int $hours): array
    {
        return $this->ids($this->waitingSelect($hours));
    }

    public function unremindedFor(int $hours): array
    {
        return $this->ids($this->waitingSelect($hours)->where('reminded_at IS NULL'));
    }

    /**
     * Keeps updated_at as it was: a reminder is not a decision, so it must not postpone the expiry
     */
    public function markReminded(int $jobId): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName(self::JOB_TABLE),
            ['reminded_at' => new Expression('NOW()'), 'updated_at' => new Expression('updated_at')],
            ['entity_id = ?' => $jobId]
        );
    }

    public function waitingSince(int $jobId): ?\DateTimeImmutable
    {
        $connection = $this->resourceConnection->getConnection();
        $updatedAt = $connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName(self::JOB_TABLE), ['updated_at'])->where('entity_id = ?', $jobId)
        );

        return is_string($updatedAt) && $updatedAt !== '' ? new \DateTimeImmutable($updatedAt, new \DateTimeZone('UTC')) : null;
    }

    private function waitingSelect(int $hours): Select
    {
        return $this->resourceConnection->getConnection()->select()
            ->from($this->resourceConnection->getTableName(self::JOB_TABLE), ['entity_id'])
            ->where('status = ?', JobStatus::Paused->value)
            ->where('proposed_items > 0')
            ->where('updated_at < NOW() - INTERVAL ? HOUR', $hours)
            ->order('entity_id ASC');
    }

    /**
     * @return list<int>
     */
    private function ids(Select $select): array
    {
        return array_values(array_map('intval', $this->resourceConnection->getConnection()->fetchCol($select)));
    }
}
