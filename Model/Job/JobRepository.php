<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Service\Job\JobEvents;
use MagoAssistant\Mago\Service\Job\JobGuard;
use MagoAssistant\Mago\Service\Job\JobStatusMessage;

class JobRepository implements JobRepositoryInterface
{
    private const JOB_TABLE = 'mago_job';
    private const ITEM_TABLE = 'mago_job_item';
    private const INSERT_CHUNK = 500;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Json $json,
        private readonly JobStatusMessage $statusMessage,
        private readonly JobEvents $events
    ) {
    }

    public function create(NewJob $newJob): int
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();

        try {
            $connection->insert($this->table(self::JOB_TABLE), [
                'type' => $newJob->type,
                'admin_user_id' => $newJob->adminUserId,
                'conversation_id' => $newJob->conversationId,
                'title' => mb_substr($newJob->title, 0, 255),
                'definition' => $this->json->serialize($newJob->definition),
                'status' => $this->initialStatus($newJob)->value,
                'starts_at' => $newJob->startsAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'status_message' => $newJob->awaitsApproval ? $this->approvalMessage(count($newJob->items)) : null,
                'total_items' => count($newJob->items),
                'proposed_items' => $newJob->awaitsApproval ? count($newJob->items) : 0,
                'pause_after_items' => $newJob->pauseAfterItems,
                'ai_token_budget' => $newJob->aiTokenBudget,
            ]);
            $jobId = (int)$connection->lastInsertId($this->table(self::JOB_TABLE));
            $this->insertItems($jobId, $newJob->items, $newJob->awaitsApproval ? ItemStatus::Proposed : ItemStatus::Pending);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        $this->announceCreated($jobId);

        return $jobId;
    }

    public function getById(int $jobId): ?Job
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from($this->table(self::JOB_TABLE))->where('entity_id = ?', $jobId)
        );

        return $row ? $this->toJob($row) : null;
    }

    public function nextRunnable(int $afterJobId = 0): ?Job
    {
        return $this->firstRunnableAfter($afterJobId) ?? ($afterJobId > 0 ? $this->firstRunnableAfter(0) : null);
    }

    private function firstRunnableAfter(int $jobId): ?Job
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->table(self::JOB_TABLE))
                ->where('status IN (?)', [JobStatus::Running->value, JobStatus::Queued->value])
                ->where('entity_id > ?', $jobId)
                ->order('entity_id ASC')
                ->limit(1)
        );

        return $row ? $this->toJob($row) : null;
    }

    public function markRunning(int $jobId): bool
    {
        return $this->resourceConnection->getConnection()->update(
            $this->table(self::JOB_TABLE),
            [
                'status' => JobStatus::Running->value,
                'status_message' => null,
                'started_at' => new Expression('COALESCE(started_at, NOW())'),
            ],
            [
                'entity_id = ?' => $jobId,
                'status IN (?)' => [JobStatus::Queued->value, JobStatus::Running->value],
            ]
        ) > 0 || $this->getById($jobId)?->status === JobStatus::Running;
    }

    public function changeStatus(int $jobId, JobStatus $status, string $message = ''): void
    {
        $previous = $this->getById($jobId)?->status;
        $this->resourceConnection->getConnection()->update(
            $this->table(self::JOB_TABLE),
            $this->statusColumns($status, $message),
            ['entity_id = ?' => $jobId]
        );
        $this->announceStatus($jobId, $previous);
    }

    public function transition(int $jobId, array $from, JobStatus $to, string $message = ''): bool
    {
        $previous = $this->getById($jobId)?->status;
        $isChanged = $this->resourceConnection->getConnection()->update(
            $this->table(self::JOB_TABLE),
            $this->statusColumns($to, $message),
            [
                'entity_id = ?' => $jobId,
                'status IN (?)' => array_map(static fn (JobStatus $status): string => $status->value, $from),
            ]
        ) > 0;
        if ($isChanged) {
            $this->announceStatus($jobId, $previous);
        }

        return $isChanged;
    }

    private function announceCreated(int $jobId): void
    {
        $job = $this->getById($jobId);
        if ($job === null) {
            return;
        }

        $this->events->created($job);
        $this->announceWaiting($job);
    }

    /**
     * A move to the same status (a new message only) is not a status change and announces nothing
     */
    private function announceStatus(int $jobId, ?JobStatus $previous): void
    {
        $job = $this->getById($jobId);
        if ($job === null || $job->status === $previous) {
            return;
        }

        $this->events->statusChanged($job, $previous);
        $this->announceWaiting($job);
    }

    private function announceWaiting(Job $job): void
    {
        if ($job->status !== JobStatus::Paused) {
            return;
        }

        $connection = $this->resourceConnection->getConnection();
        $proposals = (int)$connection->fetchOne(
            $connection->select()
                ->from($this->table(self::ITEM_TABLE), ['COUNT(*)'])
                ->where('job_id = ?', $job->id)
                ->where('status = ?', ItemStatus::Proposed->value)
        );
        if ($proposals > 0) {
            $this->events->awaitsApproval($job, $proposals);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function statusColumns(JobStatus $status, string $message): array
    {
        return [
            'status' => $status->value,
            'status_message' => $message === '' ? null : $message,
            'finished_at' => $status->isFinished() ? new Expression('NOW()') : null,
            'reminded_at' => null,
        ];
    }

    public function updateCounters(int $jobId, array $counts): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->table(self::JOB_TABLE),
            [
                'applied_items' => $counts[ItemStatus::Applied->value] ?? 0,
                'failed_items' => $counts[ItemStatus::Failed->value] ?? 0,
                'skipped_items' => ($counts[ItemStatus::Skipped->value] ?? 0)
                    + ($counts[ItemStatus::NotStarted->value] ?? 0)
                    + ($counts[ItemStatus::Rejected->value] ?? 0)
                    + ($counts[ItemStatus::Expired->value] ?? 0),
                'unverified_items' => $counts[ItemStatus::Unverified->value] ?? 0,
                'proposed_items' => $counts[ItemStatus::Proposed->value] ?? 0,
            ],
            ['entity_id = ?' => $jobId]
        );
    }

    public function addAiTokens(int $jobId, int $tokens): void
    {
        if ($tokens <= 0) {
            return;
        }

        $this->resourceConnection->getConnection()->update(
            $this->table(self::JOB_TABLE),
            ['ai_tokens_used' => new Expression('ai_tokens_used + ' . $tokens)],
            ['entity_id = ?' => $jobId]
        );
    }

    public function raiseAiTokenBudget(int $jobId, int $budget): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->table(self::JOB_TABLE),
            ['ai_token_budget' => $budget],
            ['entity_id = ?' => $jobId]
        );
    }

    public function acceptFailuresSoFar(int $jobId, int $done, int $failed): void
    {
        $job = $this->getById($jobId);
        if ($job === null) {
            return;
        }

        $this->resourceConnection->getConnection()->update(
            $this->table(self::JOB_TABLE),
            ['definition' => $this->json->serialize([JobGuard::ACCEPTED_FAILURES => ['done' => $done, 'failed' => $failed]] + $job->definition)],
            ['entity_id = ?' => $jobId]
        );
    }

    public function clearPauseAfterItems(int $jobId): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->table(self::JOB_TABLE),
            ['pause_after_items' => null],
            ['entity_id = ?' => $jobId]
        );
    }

    private function approvalMessage(int $count): string
    {
        return $this->statusMessage->forProposals([ItemStatus::Proposed->value => $count]);
    }

    /**
     * @param list<NewJobItem> $items
     */
    private function insertItems(int $jobId, array $items, ItemStatus $status): void
    {
        $rows = array_map(
            fn (NewJobItem $item): array => [
                'job_id' => $jobId,
                'entity_type' => $item->entityType,
                'entity_ref' => $item->entityRef,
                'label' => $item->label === '' ? null : mb_substr($item->label, 0, 255),
                'payload' => $item->payload === [] ? null : $this->json->serialize($item->payload),
                'status' => $status->value,
            ],
            $items
        );

        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $this->resourceConnection->getConnection()->insertMultiple($this->table(self::ITEM_TABLE), $chunk);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toJob(array $row): Job
    {
        $definition = $this->json->unserialize((string)$row['definition']);

        return new Job(
            (int)$row['entity_id'],
            (string)$row['type'],
            (int)$row['admin_user_id'],
            $row['conversation_id'] === null ? null : (int)$row['conversation_id'],
            (string)$row['title'],
            is_array($definition) ? $definition : [],
            JobStatus::from((string)$row['status']),
            (string)($row['status_message'] ?? ''),
            $row['pause_after_items'] === null ? null : (int)$row['pause_after_items'],
            $row['ai_token_budget'] === null ? null : (int)$row['ai_token_budget'],
            (int)$row['ai_tokens_used'],
            empty($row['starts_at']) ? null : new \DateTimeImmutable((string)$row['starts_at'], new \DateTimeZone('UTC'))
        );
    }

    private function initialStatus(NewJob $newJob): JobStatus
    {
        return match (true) {
            $newJob->awaitsApproval => JobStatus::Paused,
            $newJob->startsAt !== null => JobStatus::Scheduled,
            default => JobStatus::Queued,
        };
    }

    public function releaseDueJobs(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $due = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->table(self::JOB_TABLE), ['entity_id'])
                ->where('status = ?', JobStatus::Scheduled->value)
                ->where('starts_at <= UTC_TIMESTAMP()')
        ));

        return array_values(array_filter(
            $due,
            fn (int $jobId): bool => $this->transition($jobId, [JobStatus::Scheduled], JobStatus::Queued)
        ));
    }

    private function table(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}
