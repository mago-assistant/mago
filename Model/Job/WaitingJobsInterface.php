<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

/**
 * Jobs whose proposed changes wait for an admin, found by how long nothing happened to them
 */
interface WaitingJobsInterface
{
    /**
     * @return list<int> Jobs with proposals that nobody touched for at least this many hours
     */
    public function untouchedFor(int $hours): array;

    /**
     * @return list<int> The same, left out the ones whose admin was already reminded
     */
    public function unremindedFor(int $hours): array;

    public function markReminded(int $jobId): void;

    /**
     * When the job was last touched, in UTC: its proposals expire this many days after it
     */
    public function waitingSince(int $jobId): ?\DateTimeImmutable;
}
