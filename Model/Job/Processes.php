<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Service\Time\StoreTimezoneInterface;
use Psr\Clock\ClockInterface;

/**
 * What runs in the background, for the Processes view of the chat panel: what waits for the admin,
 * what runs, what is planned and what finished today. Each entry opens its own page, where the
 * controls are. The badge counts what waits for the admin and what runs; it comes with every admin
 * page, so its query stays on the status index.
 */
class Processes
{
    private const JOB_TABLE = 'mago_job';
    private const AUTOMATION_TABLE = 'mago_automation';
    private const PER_GROUP = 10;
    private const AUTOMATIONS_SHOWN = 5;
    private const PERCENT = 100;
    private const DATE_FORMAT = 'Y-m-d H:i:s';
    private const COLUMNS = [
        'entity_id', 'title', 'status', 'total_items', 'applied_items', 'failed_items', 'skipped_items',
        'unverified_items', 'proposed_items', 'starts_at', 'finished_at',
    ];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly UrlInterface $backendUrl,
        private readonly StoreTimezoneInterface $storeTimezone,
        private readonly ClockInterface $clock
    ) {
    }

    /**
     * @return array{badge: int, groups: list<array{key: string, label: string, entries: list<array<string, mixed>>}>}
     */
    public function overview(bool $isShowingAutomations): array
    {
        return [
            'badge' => $this->badge(),
            'groups' => [
                ['key' => 'waiting', 'label' => (string)__('Waiting for approval'), 'entries' => array_map($this->waitingEntry(...), $this->jobs(JobView::WaitingForApproval->condition('job')))],
                ['key' => 'running', 'label' => (string)__('Running'), 'entries' => array_map($this->runningEntry(...), $this->jobs(JobView::Running->condition('job')))],
                [
                    'key' => 'scheduled',
                    'label' => (string)__('Scheduled'),
                    'entries' => array_merge(
                        array_map($this->scheduledEntry(...), $this->jobs(JobView::Scheduled->condition('job'), 'job.starts_at ASC')),
                        $isShowingAutomations ? array_map($this->automationEntry(...), $this->automations()) : []
                    ),
                ],
                ['key' => 'finished', 'label' => (string)__('Finished today'), 'entries' => array_map($this->finishedEntry(...), $this->finishedToday())],
            ],
        ];
    }

    /**
     * The jobs that wait for the admin's approval or run: one count over the status index, cheap
     * enough for every admin page
     */
    public function badge(): int
    {
        $connection = $this->resourceConnection->getConnection();

        return (int)$connection->fetchOne(
            $connection->select()
                ->from(['job' => $this->resourceConnection->getTableName(self::JOB_TABLE)], ['COUNT(*)'])
                ->where('job.status IN (?)', [JobStatus::Paused->value, JobStatus::Queued->value, JobStatus::Running->value])
                ->where(sprintf("job.status <> '%s' OR job.proposed_items > 0", JobStatus::Paused->value))
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jobs(string $condition, string $order = 'job.entity_id DESC'): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_values($connection->fetchAll(
            $connection->select()
                ->from(['job' => $this->resourceConnection->getTableName(self::JOB_TABLE)], self::COLUMNS)
                ->where($condition)
                ->order($order)
                ->limit(self::PER_GROUP)
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function finishedToday(): array
    {
        $startOfDay = $this->clock->now()->setTimezone($this->storeTimezone->timezone())->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'));
        $statuses = [JobStatus::Completed->value, JobStatus::Failed->value, JobStatus::Cancelled->value];
        $connection = $this->resourceConnection->getConnection();

        return array_values($connection->fetchAll(
            $connection->select()
                ->from(['job' => $this->resourceConnection->getTableName(self::JOB_TABLE)], self::COLUMNS)
                ->where('job.status IN (?)', $statuses)
                ->where('job.finished_at >= ?', $startOfDay->format(self::DATE_FORMAT))
                ->order('job.finished_at DESC')
                ->limit(self::PER_GROUP)
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function automations(): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_values($connection->fetchAll(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::AUTOMATION_TABLE), ['entity_id', 'name', 'next_run_at'])
                ->where('status = ?', 'active')
                ->where('next_run_at IS NOT NULL')
                ->order('next_run_at ASC')
                ->limit(self::AUTOMATIONS_SHOWN)
        ));
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function waitingEntry(array $job): array
    {
        $proposed = (int)$job['proposed_items'];

        return $this->jobEntry($job, (string)($proposed === 1
            ? __('1 change waits for your approval')
            : __('%1 changes wait for your approval', $proposed)));
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function runningEntry(array $job): array
    {
        $total = max(1, (int)$job['total_items']);
        $done = (int)$job['applied_items'] + (int)$job['failed_items'] + (int)$job['skipped_items'] + (int)$job['unverified_items'];
        $failed = (int)$job['failed_items'];
        $line = (string)__('%1 of %2 products', $done, (int)$job['total_items'])
            . ($failed === 0 ? '' : ' · ' . (string)($failed === 1 ? __('1 failed') : __('%1 failed', $failed)));

        return ['progress' => intdiv($done * self::PERCENT, $total)] + $this->jobEntry($job, $line);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function scheduledEntry(array $job): array
    {
        return $this->jobEntry($job, (string)__('Starts %1', $this->shown((string)$job['starts_at'])));
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function finishedEntry(array $job): array
    {
        $status = JobStatus::from((string)$job['status']);
        $failed = (int)$job['failed_items'] + (int)$job['unverified_items'];
        $line = $status === JobStatus::Completed
            ? (string)__('%1 saved', (int)$job['applied_items']) . ($failed === 0 ? '' : ' · ' . (string)__('%1 with problems', $failed))
            : $status->label();

        return ['tone' => match (true) {
            $failed > 0, $status === JobStatus::Failed => 'problem',
            $status === JobStatus::Cancelled => 'stopped',
            default => 'done',
        }] + $this->jobEntry($job, $line);
    }

    /**
     * @param array<string, mixed> $automation
     * @return array<string, mixed>
     */
    private function automationEntry(array $automation): array
    {
        $nextRun = new \DateTimeImmutable((string)$automation['next_run_at'], new \DateTimeZone('UTC'));
        $isOverdue = $nextRun < $this->clock->now();

        return array_filter([
            'title' => (string)$automation['name'],
            'line' => $isOverdue
                ? (string)__('Automation, due since %1: waiting for Magento cron', $this->storeTimezone->format($nextRun))
                : (string)__('Automation, next run %1', $this->storeTimezone->format($nextRun)),
            'url' => $this->backendUrl->getUrl('mago/automations/view', ['id' => (int)$automation['entity_id']]),
            'tone' => $isOverdue ? 'problem' : null,
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $job
     * @return array{title: string, line: string, url: string}
     */
    private function jobEntry(array $job, string $line): array
    {
        return [
            'title' => (string)$job['title'],
            'line' => $line,
            'url' => $this->backendUrl->getUrl('mago/jobs/view', ['id' => (int)$job['entity_id']]),
        ];
    }

    private function shown(string $utc): string
    {
        return $this->storeTimezone->format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
    }
}
