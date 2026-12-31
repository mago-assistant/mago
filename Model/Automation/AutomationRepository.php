<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Automation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationException;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\NewAutomation;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Service\Automation\Notification\Notified;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Service\Error\ErrorReporter;

class AutomationRepository implements AutomationRepositoryInterface
{
    private const TABLE = 'mago_automation';
    private const RUN_TABLE = 'mago_automation_run';
    private const DATE_FORMAT = 'Y-m-d H:i:s';
    private const MAX_SUMMARY_LENGTH = 1000;
    private const MAX_NOTIFIED_LENGTH = 255;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Json $json,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    public function create(NewAutomation $automation, \DateTimeImmutable $nextRunAt): int
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insert($this->table(self::TABLE), [
            'admin_user_id' => $automation->adminUserId,
            'name' => mb_substr($automation->name, 0, 255),
            'type' => $automation->type,
            'definition' => $this->json->serialize($automation->definition),
            'schedule' => $this->json->serialize($automation->schedule->toArray()),
            'recipients' => $this->json->serialize($automation->recipients->toArray()),
            'status' => AutomationStatus::Active->value,
            'next_run_at' => $this->utc($nextRunAt),
        ]);

        return (int)$connection->lastInsertId($this->table(self::TABLE));
    }

    public function getById(int $automationId): ?Automation
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from($this->table(self::TABLE))->where('entity_id = ?', $automationId)
        );

        return $row ? $this->toAutomation($row) : null;
    }

    public function forOwner(int $adminUserId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()->from($this->table(self::TABLE))->where('admin_user_id = ?', $adminUserId)->order('entity_id ASC')
        );

        return array_values(array_map($this->toAutomation(...), $rows));
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->table(self::TABLE))
                ->where('status = ?', AutomationStatus::Active->value)
                ->where('next_run_at <= ?', $this->utc($now))
                ->order('next_run_at ASC')
                ->limit($limit)
        );

        return array_values(array_map($this->toAutomation(...), $rows));
    }

    public function claimRun(int $automationId, \DateTimeImmutable $wasDueAt, \DateTimeImmutable $nextRunAt): bool
    {
        return $this->resourceConnection->getConnection()->update(
            $this->table(self::TABLE),
            ['next_run_at' => $this->utc($nextRunAt)],
            [
                'entity_id = ?' => $automationId,
                'next_run_at = ?' => $this->utc($wasDueAt),
                'status = ?' => AutomationStatus::Active->value,
            ]
        ) > 0;
    }

    public function nextRunAt(int $automationId): ?\DateTimeImmutable
    {
        $connection = $this->resourceConnection->getConnection();
        $value = $connection->fetchOne(
            $connection->select()->from($this->table(self::TABLE), ['next_run_at'])->where('entity_id = ?', $automationId)
        );

        return is_string($value) && $value !== '' ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : null;
    }

    public function changeStatus(int $automationId, AutomationStatus $status, string $message = ''): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->table(self::TABLE),
            ['status' => $status->value, 'status_message' => $message === '' ? null : $message],
            ['entity_id = ?' => $automationId]
        );
    }

    public function scheduleNextRun(int $automationId, \DateTimeImmutable $nextRunAt): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->table(self::TABLE),
            ['next_run_at' => $this->utc($nextRunAt)],
            ['entity_id = ?' => $automationId]
        );
    }

    public function recordRun(int $automationId, RunResult $result): void
    {
        $columns = ['last_run_at' => new Expression('UTC_TIMESTAMP()'), 'last_run_status' => $result->status->value];
        if ($result->state !== null) {
            $columns['state'] = $this->json->serialize($result->state);
        }

        $this->resourceConnection->getConnection()->update($this->table(self::TABLE), $columns, ['entity_id = ?' => $automationId]);
    }

    public function delete(int $automationId): void
    {
        $this->resourceConnection->getConnection()->delete($this->table(self::TABLE), ['entity_id = ?' => $automationId]);
    }

    public function startRun(int $automationId): int
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insert($this->table(self::RUN_TABLE), [
            'automation_id' => $automationId,
            'status' => RunStatus::Running->value,
            'started_at' => new Expression('UTC_TIMESTAMP()'),
        ]);

        return (int)$connection->lastInsertId($this->table(self::RUN_TABLE));
    }

    public function finishRun(int $runId, RunResult $result, Notified $notified): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->table(self::RUN_TABLE),
            [
                'status' => $result->status->value,
                'summary' => mb_substr($result->summary, 0, self::MAX_SUMMARY_LENGTH),
                'conversation_id' => $result->conversationId,
                'job_id' => $result->jobId,
                'notified_count' => $notified->count(),
                'notified_to' => mb_substr($notified->describe(), 0, self::MAX_NOTIFIED_LENGTH),
                'finished_at' => new Expression('UTC_TIMESTAMP()'),
            ],
            ['entity_id = ?' => $runId]
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toAutomation(array $row): Automation
    {
        return new Automation(
            (int)$row['entity_id'],
            (int)$row['admin_user_id'],
            (string)$row['name'],
            (string)$row['type'],
            $this->decode($row['definition']),
            $this->schedule((int)$row['entity_id'], $row['schedule']),
            $this->recipients((int)$row['entity_id'], $row['recipients']),
            $this->decode($row['state']),
            AutomationStatus::from((string)$row['status']),
            (string)($row['status_message'] ?? '')
        );
    }

    /**
     * A schedule that no longer reads (changed by hand, or an older format) falls back to once a day,
     * so one broken row does not stop every automation; the log says which one it is
     */
    private function schedule(int $automationId, mixed $json): Schedule
    {
        try {
            return Schedule::fromArray($this->decode($json));
        } catch (AutomationException $exception) {
            $this->errorReporter->log(sprintf('Automation #%d has an unreadable schedule, it runs daily', $automationId), $exception);

            return Schedule::fromArray(['frequency' => Schedule::DAILY]);
        }
    }

    /**
     * Unreadable recipients fall back to the owner and the admin inbox, the defaults, so a problem is
     * still heard about; the log says which automation it is
     */
    private function recipients(int $automationId, mixed $json): Recipients
    {
        try {
            return Recipients::fromArray($this->decode($json));
        } catch (AutomationException $exception) {
            $this->errorReporter->log(sprintf('Automation #%d has unreadable recipients, it notifies its owner', $automationId), $exception);

            return Recipients::fromArray([]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $decoded = $this->json->unserialize($json);

        return is_array($decoded) ? $decoded : [];
    }

    private function utc(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(self::DATE_FORMAT);
    }

    private function table(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}
