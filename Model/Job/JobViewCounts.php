<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use Magento\Framework\App\ResourceConnection;

/**
 * How many jobs each view of the job list holds, in one query over the job table
 */
class JobViewCounts
{
    private const JOB_TABLE = 'mago_job';
    private const ALIAS = 'job';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<string, int> JobView value => number of jobs
     */
    public function all(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from(
                [self::ALIAS => $this->resourceConnection->getTableName(self::JOB_TABLE)],
                array_combine(
                    array_map(static fn (JobView $view): string => $view->value, JobView::cases()),
                    array_map(
                        static fn (JobView $view): \Zend_Db_Expr => new \Zend_Db_Expr(sprintf('COALESCE(SUM(%s), 0)', $view->condition(self::ALIAS))),
                        JobView::cases()
                    )
                )
            )
        );

        return array_map('intval', is_array($row) ? $row : []);
    }
}
