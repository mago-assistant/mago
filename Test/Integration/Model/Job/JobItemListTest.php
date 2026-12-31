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
use MagoAssistant\Mago\Model\ChangeLog\ChangeLogInterface;
use MagoAssistant\Mago\Model\Job\JobItemList;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rows of the job page: one per item, with the product's SKU and name and its last change
 */
final class JobItemListTest extends TestCase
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
    public function itListsEveryItemOnceWithTheProductsSkuAndName(): void
    {
        $products = $this->fixture->products(3);
        $jobId = $this->fixture->createJob($products);

        $rows = MagentoObjectManager::get()->create(JobItemList::class)->forJob($jobId);

        self::assertCount(3, $rows);
        self::assertEqualsCanonicalizing(array_keys($products), array_column($rows, 'sku'));
        self::assertNotContains(null, array_column($rows, 'name'));
    }

    #[Test]
    public function itShowsProblemsAndApprovalsFirstWithTheLoggedChange(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(3));
        $job = $this->jobs->getById($jobId);
        [$first, $second] = $this->items->itemsWithStatus($jobId, ItemStatus::Pending, 2);
        $failed = ItemOutcome::failed('Too long', [new FieldChange('meta_title', null, 'A very long title')]);
        $this->items->saveOutcome($second->id, $failed);
        MagentoObjectManager::get()->get(ChangeLogInterface::class)->recordJobItem($job, $second, $failed);
        $this->items->saveOutcome($first->id, ItemOutcome::applied([new FieldChange('status', '1', '2')]));

        $rows = MagentoObjectManager::get()->create(JobItemList::class)->forJob($jobId);

        self::assertSame(['failed', 'pending', 'applied'], array_column($rows, 'status'));
        self::assertStringContainsString('A very long title', (string)$rows[0]['changes']);
    }

    #[Test]
    public function underReviewEveryRowKeepsItsPlaceWhateverItsStatus(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(3));
        [$first, $second, $third] = $this->items->itemsWithStatus($jobId, ItemStatus::Pending, 3);
        $this->items->saveOutcome($first->id, ItemOutcome::proposed([new FieldChange('meta_title', null, 'One')]));
        $this->items->saveOutcome($second->id, ItemOutcome::proposed([new FieldChange('meta_title', null, 'Two')]));
        $this->items->saveOutcome($third->id, ItemOutcome::proposed([new FieldChange('meta_title', null, 'Three')]));
        $this->items->moveItem($jobId, $first->id, ItemStatus::Proposed, ItemStatus::Rejected, 'Rejected by the test.');

        $rows = MagentoObjectManager::get()->create(JobItemList::class)->forReview($jobId);

        self::assertSame([(string)$first->id, (string)$second->id, (string)$third->id], array_column($rows, 'entity_id'));
    }

    #[Test]
    public function itListsOnlyTheProductsWithTheChosenStatus(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(3));
        [$first, $second] = $this->items->itemsWithStatus($jobId, ItemStatus::Pending, 2);
        $this->items->saveOutcome($first->id, ItemOutcome::failed('Too long'));
        $this->items->saveOutcome($second->id, ItemOutcome::applied([new FieldChange('status', '1', '2')]));

        $rows = MagentoObjectManager::get()->create(JobItemList::class)->withStatus($jobId, ItemStatus::Failed);

        self::assertSame([(string)$first->id], array_column($rows, 'entity_id'));
    }
}
