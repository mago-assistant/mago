<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Job;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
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
