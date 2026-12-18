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
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Model\Job\UndoJobs;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Service\Job\JobGuard;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The job and job item tables, through the real repositories
 */
final class JobStoreTest extends TestCase
{
    private JobFixture $fixture;
    private JobRepositoryInterface $jobs;
    private JobItemRepositoryInterface $items;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->jobs = $objectManager->get(JobRepositoryInterface::class);
        $this->items = $objectManager->get(JobItemRepositoryInterface::class);
        $this->fixture = new JobFixture($objectManager->get(ResourceConnection::class), $this->jobs);
    }

    protected function tearDown(): void
    {
        $this->fixture->removeEverything();
    }

    #[Test]
    public function itStoresAJobWithItsItemsAndCountsThem(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(3));

        $job = $this->jobs->getById($jobId);

        self::assertSame(JobStatus::Queued, $job?->status);
        self::assertSame(JobFixture::ADMIN_USER_ID, $job->adminUserId);
        self::assertSame(['pending' => 3], $this->items->countByStatus($jobId));
        self::assertCount(2, $this->items->itemsWithStatus($jobId, ItemStatus::Pending, 2));
    }

    #[Test]
    public function itStartsAJobThatAwaitsApprovalWithEveryItemProposed(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(2), true);

        self::assertSame(JobStatus::Paused, $this->jobs->getById($jobId)?->status);
        self::assertSame(['proposed' => 2], $this->items->countByStatus($jobId));
    }

    #[Test]
    public function itOnlyChangesAStatusFromTheOneItWasIn(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(1));

        self::assertFalse($this->jobs->transition($jobId, [JobStatus::Paused], JobStatus::Queued));
        self::assertTrue($this->jobs->transition($jobId, [JobStatus::Queued], JobStatus::Paused, 'Paused by michiel.'));
        self::assertSame('Paused by michiel.', $this->jobs->getById($jobId)?->statusMessage);
    }

    #[Test]
    public function itMovesOneItemOnlyWhenItIsInTheExpectedStatus(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(2), true);
        $itemId = $this->items->itemsWithStatus($jobId, ItemStatus::Proposed, 1)[0]->id;

        self::assertTrue($this->items->moveItem($jobId, $itemId, ItemStatus::Proposed, ItemStatus::Approved, 'Approved by michiel.'));
        self::assertFalse($this->items->moveItem($jobId, $itemId, ItemStatus::Proposed, ItemStatus::Approved, ''));
        self::assertFalse($this->items->moveItem($jobId + 1, $itemId, ItemStatus::Approved, ItemStatus::Pending, ''));
        self::assertSame(['approved' => 1, 'proposed' => 1], $this->sorted($this->items->countByStatus($jobId)));
    }

    #[Test]
    public function jobsTakeTurnsAndTheLastOneHandsBackToTheOldest(): void
    {
        $first = $this->fixture->createJob($this->fixture->products(1));
        $second = $this->fixture->createJob($this->fixture->products(1));

        self::assertSame($second, $this->jobs->nextRunnable($first)?->id);
        self::assertLessThanOrEqual($first, $this->jobs->nextRunnable($second)?->id ?? PHP_INT_MAX);
    }

    #[Test]
    public function itReplacesTheProposedValueOfAFieldOnlyWhileItWaits(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(1));
        $item = $this->items->itemsWithStatus($jobId, ItemStatus::Pending, 1)[0];
        $this->items->saveOutcome($item->id, ItemOutcome::proposed([new FieldChange('meta_description', 'Old', 'Written by the AI')]));

        $isRevised = $this->items->reviseProposal($jobId, $item->id, 'meta_description', 'Written by michiel', 'Edited by michiel.');
        $isSavedAgain = $this->items->reviseProposal($jobId, $item->id, 'meta_description', 'Written by michiel', 'Edited by michiel.');
        $isOtherFieldRevised = $this->items->reviseProposal($jobId, $item->id, 'name', 'Other', '');
        $this->items->moveItem($jobId, $item->id, ItemStatus::Proposed, ItemStatus::Approved, '');
        $isRevisedAfterApproval = $this->items->reviseProposal($jobId, $item->id, 'meta_description', 'Too late', '');

        $payload = $this->items->itemsWithStatus($jobId, ItemStatus::Approved, 1)[0]->payload;
        self::assertSame([true, true, false, false], [$isRevised, $isSavedAgain, $isOtherFieldRevised, $isRevisedAfterApproval]);
        self::assertSame(['meta_description' => 'Written by michiel'], $payload['proposal']);
        self::assertSame([['field' => 'meta_description', 'old' => 'Old', 'new' => 'Written by michiel']], $this->sortedChanges($payload['proposed_changes']));
    }

    #[Test]
    public function aScheduledJobIsReleasedToTheQueueOnlyOnceItsMomentHasCome(): void
    {
        $utc = new \DateTimeZone('UTC');
        $due = $this->fixture->createJob($this->fixture->products(1), false, 'Due', new \DateTimeImmutable('-2 minutes', $utc));
        $later = $this->fixture->createJob($this->fixture->products(1), false, 'Later', new \DateTimeImmutable('+2 hours', $utc));

        $released = $this->jobs->releaseDueJobs();

        self::assertContains($due, $released);
        self::assertNotContains($later, $released);
        self::assertSame(JobStatus::Queued, $this->jobs->getById($due)?->status);
        self::assertSame(JobStatus::Scheduled, $this->jobs->getById($later)?->status);
        self::assertNotNull($this->jobs->getById($later)?->startsAt);
        self::assertNotSame($later, $this->jobs->nextRunnable($due)?->id, 'A job for later is never picked up early');
    }

    /**
     * @param list<array<string, ?string>> $changes
     * @return list<array<string, ?string>>
     */
    private function sortedChanges(array $changes): array
    {
        return array_map(static fn (array $change): array => ['field' => $change['field'], 'old' => $change['old'], 'new' => $change['new']], $changes);
    }

    #[Test]
    public function itFindsTheOpenUndoJobOfAJob(): void
    {
        $undone = $this->fixture->createJob($this->fixture->products(1));
        $undoJobId = $this->jobs->create(new NewJob(
            JobFixture::JOB_TYPE,
            JobFixture::ADMIN_USER_ID,
            'Undo',
            [ProductUpdateJobHandler::REVERT_OF => $undone],
            [new NewJobItem('product', '1')],
            null,
            null,
            null,
            true
        ));
        $undoJobs = MagentoObjectManager::get()->create(UndoJobs::class);
        $whileOpen = $undoJobs->openUndoJobOf($undone);

        $this->jobs->changeStatus($undoJobId, JobStatus::Cancelled);

        self::assertSame($undoJobId, $whileOpen);
        self::assertNull($undoJobs->openUndoJobOf($undone));
        self::assertNull($undoJobs->openUndoJobOf($undone + 100000));
    }

    #[Test]
    public function itKeepsTheAcceptedFailuresInTheJobDefinition(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(1));

        $this->jobs->acceptFailuresSoFar($jobId, 10, 2);

        $definition = $this->jobs->getById($jobId)?->definition ?? [];
        self::assertSame(['done' => 10, 'failed' => 2], $definition[JobGuard::ACCEPTED_FAILURES]);
        self::assertSame(['set_values' => ['status' => '1'], 'store_id' => 0], $definition['change']);
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }
}
