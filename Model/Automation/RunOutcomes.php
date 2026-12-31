<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Automation;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Automation\RunStatus;

/**
 * A run whose changes waited for approval ends when its job does: the run and the automation's last
 * result follow the job, instead of saying "Waiting for approval" after the job was done or cancelled
 */
class RunOutcomes
{
    private const RUN_TABLE = 'mago_automation_run';
    private const AUTOMATION_TABLE = 'mago_automation';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function followJob(int $jobId, RunStatus $outcome, string $summary): void
    {
        $connection = $this->resourceConnection->getConnection();
        $runTable = $this->resourceConnection->getTableName(self::RUN_TABLE);
        $automationIds = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($runTable, ['automation_id'])
                ->where('job_id = ?', $jobId)
                ->where('status = ?', RunStatus::WaitingForApproval->value)
        ));
        if ($automationIds === []) {
            return;
        }

        $connection->update(
            $runTable,
            ['status' => $outcome->value, 'summary' => $summary],
            ['job_id = ?' => $jobId, 'status = ?' => RunStatus::WaitingForApproval->value]
        );
        $connection->update(
            $this->resourceConnection->getTableName(self::AUTOMATION_TABLE),
            ['last_run_status' => $outcome->value],
            ['entity_id IN (?)' => $automationIds, 'last_run_status = ?' => RunStatus::WaitingForApproval->value]
        );
    }
}
