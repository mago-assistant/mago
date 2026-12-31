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
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The SQL behind the Background Jobs and Change Log grids, with their computed and joined columns
 */
final class JobGridsTest extends TestCase
{
    private JobFixture $fixture;
    private JobRepositoryInterface $jobs;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->jobs = $objectManager->get(JobRepositoryInterface::class);
        $this->fixture = new JobFixture($objectManager->get(ResourceConnection::class), $this->jobs);
    }

    protected function tearDown(): void
    {
        $this->fixture->removeEverything();
    }

    #[Test]
    public function theJobsGridFiltersOnWhatNeedsTheAdmin(): void
    {
        $waiting = $this->fixture->createJob($this->fixture->products(2), true, 'Waiting job');
        $this->fixture->createJob($this->fixture->products(2), false, 'Quiet job');
        $this->jobs->updateCounters($waiting, ['proposed' => 2]);

        $collection = MagentoObjectManager::get()->create('MagoJobGridCollection');
        $collection->addFieldToFilter('admin_user_id', JobFixture::ADMIN_USER_ID);
        $collection->addFieldToFilter('attention_items', ['gt' => 0]);

        self::assertSame(['Waiting job'], array_column($collection->getData(), 'title'));
        self::assertSame('2', $collection->getFirstItem()->getData('attention_items'));
    }

    #[Test]
    public function theChangeLogGridShowsTheJobTitleAndFiltersOnTheJob(): void
    {
        $jobId = $this->fixture->createJob($this->fixture->products(2), false, 'Logged job');
        $this->fixture->createJob($this->fixture->products(1), false, 'Other job');
        $items = MagentoObjectManager::get()->get(JobItemRepositoryInterface::class);
        $item = $items->itemsWithStatus($jobId, ItemStatus::Pending, 1)[0];
        MagentoObjectManager::get()->get(ChangeLogInterface::class)->recordJobItem(
            $this->jobs->getById($jobId),
            $item,
            ItemOutcome::applied([new FieldChange('status', '1', '2')])
        );

        $collection = MagentoObjectManager::get()->create('MagoChangeLogGridCollection');
        $collection->addFieldToFilter('job_id', $jobId);

        self::assertSame(['Logged job'], array_column($collection->getData(), 'job_title'));
    }
}
