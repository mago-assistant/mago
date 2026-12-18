<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobItem;

class JobItemRepository implements JobItemRepositoryInterface
{
    /** The values to write once approved */
    public const PROPOSAL = 'proposal';

    /** The proposed changes with the value before, shown while they wait and after a rejection */
    public const PROPOSED_CHANGES = 'proposed_changes';

    private const TABLE = 'mago_job_item';
    private const JOB_TABLE = 'mago_job';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Json $json
    ) {
    }

    public function itemsWithStatus(int $jobId, ItemStatus $status, int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->table())
                ->where('job_id = ?', $jobId)
                ->where('status = ?', $status->value)
                ->order('entity_id ASC')
                ->limit($limit)
        );

        return array_values(array_map($this->toItem(...), $rows));
    }

    public function markItemRunning(int $itemId): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->table(),
            ['status' => ItemStatus::Running->value],
            ['entity_id = ?' => $itemId]
        );
    }

    public function saveOutcome(int $itemId, ItemOutcome $outcome): void
    {
        $columns = [
            'status' => $outcome->status->value,
            'message' => $outcome->message === '' ? null : mb_substr($outcome->message, 0, 2000),
            'processed_at' => new Expression('NOW()'),
        ];
        if ($outcome->status === ItemStatus::Proposed) {
            $columns['payload'] = $this->json->serialize($this->payloadWithProposal($itemId, $outcome));
        }

        $this->resourceConnection->getConnection()->update($this->table(), $columns, ['entity_id = ?' => $itemId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadWithProposal(int $itemId, ItemOutcome $outcome): array
    {
        $connection = $this->resourceConnection->getConnection();
        $stored = $connection->fetchOne(
            $connection->select()->from($this->table(), ['payload'])->where('entity_id = ?', $itemId)
        );
        $payload = is_string($stored) && $stored !== '' ? $this->json->unserialize($stored) : [];

        return [
            self::PROPOSAL => array_combine(
                array_map(static fn (FieldChange $change): string => $change->field, $outcome->changes),
                array_map(static fn (FieldChange $change): ?string => $change->newValue, $outcome->changes)
            ),
            self::PROPOSED_CHANGES => array_map(static fn (FieldChange $change): array => $change->toArray(), $outcome->changes),
        ] + (is_array($payload) ? $payload : []);
    }

    public function reviseProposal(int $jobId, int $itemId, string $field, string $value, string $message): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $stored = $connection->fetchOne(
            $connection->select()
                ->from($this->table(), ['payload'])
                ->where('entity_id = ?', $itemId)
                ->where('job_id = ?', $jobId)
                ->where('status = ?', ItemStatus::Proposed->value)
        );
        $payload = is_string($stored) && $stored !== '' ? $this->json->unserialize($stored) : null;
        if (!is_array($payload) || !array_key_exists($field, $payload[self::PROPOSAL] ?? [])) {
            return false;
        }

        $payload[self::PROPOSAL][$field] = $value;
        $payload[self::PROPOSED_CHANGES] = array_map(
            static fn (array $change): array => ($change['field'] ?? null) === $field ? ['new' => $value] + $change : $change,
            $payload[self::PROPOSED_CHANGES] ?? []
        );

        $revised = (string)$this->json->serialize($payload);
        $connection->update(
            $this->table(),
            ['payload' => $revised, 'message' => $message],
            ['entity_id = ?' => $itemId, 'job_id = ?' => $jobId, 'status = ?' => ItemStatus::Proposed->value]
        );
        $this->touchJob($jobId);

        return $this->isStillProposed($jobId, $itemId, $revised);
    }

    /**
     * An approval that lands between reading the proposal and writing it moves the item on, and the
     * update then changes nothing: the editor must not be told the text was saved
     */
    private function isStillProposed(int $jobId, int $itemId, string $payload): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return $connection->fetchOne(
            $connection->select()
                ->from($this->table(), ['payload'])
                ->where('entity_id = ?', $itemId)
                ->where('job_id = ?', $jobId)
                ->where('status = ?', ItemStatus::Proposed->value)
        ) === $payload;
    }

    /**
     * An edit is activity on the job, like a decision on a proposal: its proposals do not expire right after
     */
    private function touchJob(int $jobId): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName(self::JOB_TABLE),
            ['updated_at' => new Expression('NOW()')],
            ['entity_id = ?' => $jobId]
        );
    }

    public function moveAll(int $jobId, ItemStatus $from, ItemStatus $to, string $message): int
    {
        return $this->resourceConnection->getConnection()->update(
            $this->table(),
            ['status' => $to->value, 'message' => $message === '' ? null : $message],
            ['job_id = ?' => $jobId, 'status = ?' => $from->value]
        );
    }

    public function moveItem(int $jobId, int $itemId, ItemStatus $from, ItemStatus $to, string $message): bool
    {
        return $this->resourceConnection->getConnection()->update(
            $this->table(),
            ['status' => $to->value, 'message' => $message === '' ? null : $message, 'processed_at' => new Expression('NOW()')],
            ['entity_id = ?' => $itemId, 'job_id = ?' => $jobId, 'status = ?' => $from->value]
        ) > 0;
    }

    public function countByStatus(int $jobId): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_map('intval', $connection->fetchPairs(
            $connection->select()
                ->from($this->table(), ['status', 'COUNT(*)'])
                ->where('job_id = ?', $jobId)
                ->group('status')
        ));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toItem(array $row): JobItem
    {
        $payload = $row['payload'] === null ? [] : $this->json->unserialize((string)$row['payload']);

        return new JobItem(
            (int)$row['entity_id'],
            (int)$row['job_id'],
            (string)$row['entity_type'],
            (string)$row['entity_ref'],
            is_array($payload) ? $payload : [],
            ItemStatus::from((string)$row['status']),
            (string)($row['label'] ?? '')
        );
    }

    private function table(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
