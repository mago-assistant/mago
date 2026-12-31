<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Automation;

use Magento\Framework\App\ResourceConnection;

/**
 * The recent runs of one automation, newest first, and the details its page shows next to it
 */
class AutomationRuns
{
    public const PAGE_SIZE = 50;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return list<array{entity_id: string, status: string, summary: ?string, conversation_id: ?string, job_id: ?string, notified_count: string, notified_to: ?string, started_at: string, finished_at: ?string, job_status: ?string, job_applied: ?string}>
     */
    public function forAutomation(int $automationId): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_values($connection->fetchAll(
            $connection->select()
                ->from(['r' => $this->resourceConnection->getTableName('mago_automation_run')])
                ->joinLeft(
                    ['j' => $this->resourceConnection->getTableName('mago_job')],
                    'j.entity_id = r.job_id',
                    ['job_status' => 'j.status', 'job_applied' => 'j.applied_items']
                )
                ->where('r.automation_id = ?', $automationId)
                ->order('r.entity_id DESC')
                ->limit(self::PAGE_SIZE)
        ));
    }

    /**
     * @return array{owner: string, next_run_at: ?string, created_at: ?string}
     */
    public function details(int $automationId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from(['a' => $this->resourceConnection->getTableName('mago_automation')], ['next_run_at', 'created_at'])
                ->joinLeft(['u' => $this->resourceConnection->getTableName('admin_user')], 'u.user_id = a.admin_user_id', ['owner' => 'u.username'])
                ->where('a.entity_id = ?', $automationId)
        );

        return [
            'owner' => (string)($row['owner'] ?? ''),
            'next_run_at' => $row['next_run_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }
}
