<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Time\StoreTimezoneInterface;

/**
 * Reads Magento's own records: the cron history, and when the newest order, review or customer
 * account was created. Nothing about customers leaves this class but a time.
 */
class HealthProbe implements HealthProbeInterface
{
    private const SUCCESS = 'success';
    private const ERROR = 'error';
    private const MISSED = 'missed';
    private const PENDING = 'pending';
    private const RUNNING = 'running';
    private const DATE_FORMAT = 'Y-m-d H:i:s';


    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly StoreTimezoneInterface $storeTimezone
    ) {
    }

    public function problem(HealthCheck $check, \DateTimeImmutable $now): ?string
    {
        $since = $now->modify(sprintf('-%d hours', $check->maxHours));

        return $check->type === HealthCheck::CRON_JOB ? $this->cronProblem($check, $since) : $this->recordsProblem($check, $since);
    }

    /**
     * Magento deletes the history of successful cron runs after an hour by default, so a missing
     * success says nothing for a job that runs less often. A problem is what Magento does keep: runs
     * that failed or were skipped, runs that were due but never started, or a job that is not in
     * the schedule at all.
     */
    private function cronProblem(HealthCheck $check, \DateTimeImmutable $since): ?string
    {
        $lastSuccess = $this->cronValue($check, 'MAX(finished_at)', [self::SUCCESS]);
        if ($lastSuccess !== null && $lastSuccess >= $since->format(self::DATE_FORMAT)) {
            return null;
        }
        $failedSince = $this->cronValue($check, 'MIN(scheduled_at)', [self::ERROR, self::MISSED], $since);
        if ($failedSince !== null) {
            return $lastSuccess === null
                ? (string)__('%1 failed or was skipped in the last %2 hours. %3', ucfirst($check->name()), $check->maxHours, $this->advice())
                : (string)__('%1 has not run successfully since %2: it failed or was skipped after that. %3', ucfirst($check->name()), $this->shown($lastSuccess), $this->advice());
        }
        $overdue = $this->cronValue($check, 'MIN(scheduled_at)', [self::PENDING], null, $since);
        if ($overdue !== null) {
            return (string)__('%1 was due at %2 but did not run. Magento cron may not be running. %3', ucfirst($check->name()), $this->shown($overdue), $this->advice());
        }
        if ($this->cronValue($check, 'COUNT(*)', [self::SUCCESS, self::ERROR, self::MISSED, self::PENDING, self::RUNNING]) === '0') {
            return (string)__('%1 is not in Magento\'s cron schedule, so it does not run. %2', ucfirst($check->name()), $this->advice());
        }

        return null;
    }

    /**
     * @param list<string> $statuses
     */
    private function cronValue(HealthCheck $check, string $expression, array $statuses, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $before = null): ?string
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('cron_schedule'), [new \Zend_Db_Expr($expression)])
            ->where('job_code = ?', $check->subject)
            ->where('status IN (?)', $statuses);
        if ($from !== null) {
            $select->where('scheduled_at >= ?', $from->format(self::DATE_FORMAT));
        }
        if ($before !== null) {
            $select->where('scheduled_at < ?', $before->format(self::DATE_FORMAT));
        }
        $value = $connection->fetchOne($select);

        return is_scalar($value) && (string)$value !== '' ? (string)$value : null;
    }

    private function advice(): string
    {
        return (string)__('Ask your developer or hosting company to check that Magento cron is running and that this job does not fail.');
    }

    private function recordsProblem(HealthCheck $check, \DateTimeImmutable $since): ?string
    {
        $connection = $this->resourceConnection->getConnection();
        $records = HealthCheck::RECORDS[$check->subject];
        $newest = $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName($records['table']), ['created_at'])
                ->order($records['id'] . ' DESC')
                ->limit(1)
        );

        if (is_string($newest) && $newest >= $since->format(self::DATE_FORMAT)) {
            return null;
        }

        return is_string($newest) && $newest !== ''
            ? (string)__(
                'No %1 came in for %2 hours; the newest is from %3. Check that the shop and its integrations work.',
                $check->name(),
                $check->maxHours,
                $this->shown($newest)
            )
            : (string)__('There are no %1 at all yet.', $check->name());
    }

    private function shown(string $utc): string
    {
        return $this->storeTimezone->format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
    }
}
