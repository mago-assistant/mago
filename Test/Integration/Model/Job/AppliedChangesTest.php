<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Job;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Model\ChangeLog\AppliedChanges;
use MagoAssistant\Mago\Model\ChangeLog\ChangeLogInterface;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a job saved, read back from the Change Log to undo it
 */
final class AppliedChangesTest extends TestCase
{
    private JobFixture $fixture;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->fixture = new JobFixture($objectManager->get(ResourceConnection::class), $objectManager->get(JobRepositoryInterface::class));
    }

    protected function tearDown(): void
    {
        $this->fixture->removeEverything();
    }

    #[Test]
    public function itReadsTheLastSavedChangeOfEveryItemAndLeavesOutFailures(): void
    {
        $objectManager = MagentoObjectManager::get();
        $jobId = $this->fixture->createJob($this->fixture->products(3));
        $job = $objectManager->get(JobRepositoryInterface::class)->getById($jobId);
        [$first, $second, $third] = $objectManager->get(JobItemRepositoryInterface::class)->itemsWithStatus($jobId, ItemStatus::Pending, 3);
        $changeLog = $objectManager->get(ChangeLogInterface::class);
        $changeLog->recordJobItem($job, $first, ItemOutcome::applied([new FieldChange('status', '1', '2')], 1));
        $changeLog->recordJobItem($job, $second, ItemOutcome::applied([new FieldChange('price', '10.00', '12.00')]));
        $changeLog->recordJobItem($job, $second, ItemOutcome::applied([new FieldChange('price', '12.00', '14.00')]));
        $changeLog->recordJobItem($job, $third, ItemOutcome::failed('Too long', [new FieldChange('name', 'A', 'B')]));

        $applied = $objectManager->create(AppliedChanges::class)->forJob($jobId);

        self::assertSame([$first->entityRef, $second->entityRef], array_map(static fn ($change): string => $change->entityRef, $applied));
        self::assertSame(1, $applied[0]->storeId);
        self::assertSame('12.00', $applied[1]->changes[0]->oldValue);
    }
}
