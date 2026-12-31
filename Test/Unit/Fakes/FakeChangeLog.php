<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobItem;
use MagoAssistant\Mago\Model\ChangeLog\ChangeLogInterface;

final class FakeChangeLog implements ChangeLogInterface
{
    /** @var list<array{job: int, item: string, admin: int, status: string, changes: int}> */
    private array $entries = [];

    public function recordJobItem(Job $job, JobItem $item, ItemOutcome $outcome): void
    {
        $this->entries[] = [
            'job' => $job->id,
            'item' => $item->entityRef,
            'admin' => $job->adminUserId,
            'status' => $outcome->status->value,
            'changes' => count($outcome->changes),
        ];
    }

    /**
     * @return list<array{job: int, item: string, admin: int, status: string, changes: int}>
     */
    public function entries(): array
    {
        return $this->entries;
    }
}
