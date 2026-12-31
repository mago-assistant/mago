<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Job;

use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Model\Housekeeping\RetentionInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Model\Job\WaitingJobsInterface;
use MagoAssistant\Mago\Service\Job\Reminder\JobReminder;

/**
 * The hourly upkeep of background work: proposals nobody decided on expire, admins hear once that
 * changes still wait for them, and old jobs, Change Log entries and runs are removed. Expiring comes
 * first, so nobody is reminded of a change that expires in the same run.
 */
class JobHousekeeping
{
    private const HOURS_PER_DAY = 24;

    public function __construct(
        private readonly JobsConfig $jobsConfig,
        private readonly AutomationsConfig $automationsConfig,
        private readonly WaitingJobsInterface $waitingJobs,
        private readonly JobControl $jobControl,
        private readonly JobRepositoryInterface $jobs,
        private readonly JobReminder $reminder,
        private readonly RetentionInterface $retention
    ) {
    }

    public function run(): void
    {
        $this->expireProposals();
        $this->remind();
        $this->removeOldRecords();
    }

    private function expireProposals(): void
    {
        $days = $this->jobsConfig->proposalExpiryDays();
        if ($days === 0) {
            return;
        }

        foreach ($this->waitingJobs->untouchedFor($days * self::HOURS_PER_DAY) as $jobId) {
            $this->jobControl->expireProposals($jobId, $days);
        }
    }

    /**
     * Only while jobs are switched on: a shop that switched them off does not want mail about them
     */
    private function remind(): void
    {
        $hours = $this->jobsConfig->remindAfterHours();
        if ($hours === 0 || !$this->jobsConfig->isEnabled()) {
            return;
        }

        $jobs = array_values(array_filter(array_map($this->jobs->getById(...), $this->waitingJobs->unremindedFor($hours))));
        foreach ($this->byOwner($jobs) as $adminUserId => $ownJobs) {
            if ($this->reminder->remind($adminUserId, $ownJobs)) {
                array_map(fn (Job $job) => $this->waitingJobs->markReminded($job->id), $ownJobs);
            }
        }
    }

    /**
     * One reminder per admin for all their waiting jobs, not one per job
     *
     * @param list<Job> $jobs
     * @return array<int, list<Job>>
     */
    private function byOwner(array $jobs): array
    {
        $owners = [];
        foreach ($jobs as $job) {
            $owners[$job->adminUserId][] = $job;
        }

        return $owners;
    }

    private function removeOldRecords(): void
    {
        $this->removeWhenSet($this->jobsConfig->keepJobsDays(), $this->retention->removeFinishedJobs(...));
        $this->removeWhenSet($this->jobsConfig->keepChangeLogDays(), $this->retention->removeChangeLog(...));
        $this->removeWhenSet($this->automationsConfig->keepRunsDays(), $this->retention->removeAutomationRuns(...));
    }

    /**
     * @param callable(int): int $remove
     */
    private function removeWhenSet(int $days, callable $remove): void
    {
        if ($days > 0) {
            $remove($days);
        }
    }
}
