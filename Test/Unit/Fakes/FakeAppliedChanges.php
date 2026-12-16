<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Model\ChangeLog\AppliedChange;
use MagoAssistant\Mago\Model\ChangeLog\AppliedChangesInterface;

final class FakeAppliedChanges implements AppliedChangesInterface
{
    /** @var array<int, list<AppliedChange>> */
    private array $byJob = [];

    public function withChange(int $jobId, AppliedChange $change): self
    {
        $this->byJob[$jobId][] = $change;

        return $this;
    }

    public function forJob(int $jobId): array
    {
        return $this->byJob[$jobId] ?? [];
    }
}
