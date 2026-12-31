<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Housekeeping;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use MagoAssistant\Mago\Api\Job\JobStatus;

/**
 * Deletes in small chunks, so a shop that switches retention on with years of history does not lock
 * the tables for long. A job's items are deleted before the job, in chunks of their own: a job can
 * hold a thousand items, and letting the foreign key cascade would delete them all in one statement.
 * What is left is removed by the next run.
 */
class Retention implements RetentionInterface
{
    private const JOB_TABLE = 'mago_job';
    private const JOB_ITEM_TABLE = 'mago_job_item';
    private const CHANGE_LOG_TABLE = 'mago_change_log';
    private const AUTOMATION_RUN_TABLE = 'mago_automation_run';

    private const CHUNK = 1000;
    private const JOBS_PER_RUN = 100;
    private const MAX_ITEM_DELETES_PER_RUN = 50;

    /** Up to 100,000 rows an hour: a busy shop writes more change log rows a day than one chunk */
    private const MAX_CHUNKS_PER_RUN = 100;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function removeFinishedJobs(int $olderThanDays): int
    {
        $jobIds = $this->ids(
            $this->olderThan(self::JOB_TABLE, 'finished_at', $olderThanDays, self::JOBS_PER_RUN)
                ->where('status IN (?)', $this->finishedStatuses())
        );
        if ($jobIds === []) {
            return 0;
        }

        $this->removeItemsOf($jobIds);
        $connection = $this->resourceConnection->getConnection();
        $withoutItems = $this->ids(
            $connection->select()
                ->from(['job' => $this->table(self::JOB_TABLE)], ['entity_id'])
                ->where('job.entity_id IN (?)', $jobIds)
                ->where(sprintf('NOT EXISTS (SELECT 1 FROM %s item WHERE item.job_id = job.entity_id)', $this->table(self::JOB_ITEM_TABLE)))
        );

        return $withoutItems === [] ? 0 : $connection->delete($this->table(self::JOB_TABLE), ['entity_id IN (?)' => $withoutItems]);
    }

    public function removeChangeLog(int $olderThanDays): int
    {
        return $this->removeInChunks(
            self::CHANGE_LOG_TABLE,
            fn (): Select => $this->olderThan(self::CHANGE_LOG_TABLE, 'created_at', $olderThanDays, self::CHUNK)
        );
    }

    /**
     * A run whose answer can still be read stays as long as that conversation does: the run is what
     * keeps the answer out of the chat history and reachable from the automation
     */
    public function removeAutomationRuns(int $olderThanDays): int
    {
        return $this->removeInChunks(
            self::AUTOMATION_RUN_TABLE,
            fn (): Select => $this->olderThan(self::AUTOMATION_RUN_TABLE, 'started_at', $olderThanDays, self::CHUNK)->where('conversation_id IS NULL')
        );
    }

    /**
     * Deletes chunk after chunk until nothing is left or the run's share is done, so the backlog of a
     * busy shop shrinks instead of growing
     *
     * @param callable(): Select $chunk
     */
    private function removeInChunks(string $table, callable $chunk): int
    {
        $removed = 0;
        for ($round = 0; $round < self::MAX_CHUNKS_PER_RUN; $round++) {
            $deleted = $this->removeIds($table, $this->ids($chunk()));
            $removed += $deleted;
            if ($deleted < self::CHUNK) {
                return $removed;
            }
        }

        return $removed;
    }

    /**
     * @param list<int> $jobIds
     */
    private function removeItemsOf(array $jobIds): void
    {
        $connection = $this->resourceConnection->getConnection();
        for ($round = 0; $round < self::MAX_ITEM_DELETES_PER_RUN; $round++) {
            $itemIds = $this->ids(
                $connection->select()
                    ->from($this->table(self::JOB_ITEM_TABLE), ['entity_id'])
                    ->where('job_id IN (?)', $jobIds)
                    ->limit(self::CHUNK)
            );
            if ($itemIds === []) {
                return;
            }
            $connection->delete($this->table(self::JOB_ITEM_TABLE), ['entity_id IN (?)' => $itemIds]);
        }
    }

    private function olderThan(string $table, string $column, int $days, int $limit): Select
    {
        return $this->resourceConnection->getConnection()->select()
            ->from($this->table($table), ['entity_id'])
            ->where($column . ' < NOW() - INTERVAL ? DAY', $days)
            ->order($column . ' ASC')
            ->limit($limit);
    }

    /**
     * @param list<int> $ids
     */
    private function removeIds(string $table, array $ids): int
    {
        return $ids === [] ? 0 : $this->resourceConnection->getConnection()->delete($this->table($table), ['entity_id IN (?)' => $ids]);
    }

    /**
     * @return list<int>
     */
    private function ids(Select $select): array
    {
        return array_values(array_map('intval', $this->resourceConnection->getConnection()->fetchCol($select)));
    }

    /**
     * @return list<string>
     */
    private function finishedStatuses(): array
    {
        return array_values(array_map(
            static fn (JobStatus $status): string => $status->value,
            array_filter(JobStatus::cases(), static fn (JobStatus $status): bool => $status->isFinished())
        ));
    }

    private function table(string $table): string
    {
        return $this->resourceConnection->getTableName($table);
    }
}
