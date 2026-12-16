<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Model\Job\WaitingJobsInterface;

final class FakeWaitingJobs implements WaitingJobsInterface
{
    /** @var array<int, int> job id => hours nobody touched it */
    private array $untouchedHours = [];

    /** @var list<int> */
    private array $reminded = [];

    public function withJobUntouchedFor(int $jobId, int $hours): self
    {
        $this->untouchedHours[$jobId] = $hours;

        return $this;
    }

    public function untouchedFor(int $hours): array
    {
        return array_keys(array_filter($this->untouchedHours, static fn (int $untouched): bool => $untouched >= $hours));
    }

    public function unremindedFor(int $hours): array
    {
        return array_values(array_diff($this->untouchedFor($hours), $this->reminded));
    }

    public const NOW = '2026-03-10 12:00:00';

    public function waitingSince(int $jobId): ?\DateTimeImmutable
    {
        return isset($this->untouchedHours[$jobId])
            ? (new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')))->modify(sprintf('-%d hours', $this->untouchedHours[$jobId]))
            : null;
    }

    public function markReminded(int $jobId): void
    {
        $this->reminded[] = $jobId;
    }

    /**
     * @return list<int>
     */
    public function reminded(): array
    {
        return $this->reminded;
    }
}
