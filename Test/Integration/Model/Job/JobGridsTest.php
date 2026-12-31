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
use MagoAssistant\Mago\Model\ChangeLog\ChangeLogInterface;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Model\ResourceModel\Job\Grid;
use MagoAssistant\Mago\Model\Job\JobViewCounts;
use MagoAssistant\Mago\Model\Job\JobView;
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
    public function theCountsAboveTheGridOpenTheSameJobsTheShowFilterLists(): void
    {
        $counts = MagentoObjectManager::get()->create(JobViewCounts::class);
        $before = $counts->all();
        $waiting = $this->fixture->createJob($this->fixture->products(1), true, 'Waiting job');
        $this->fixture->createJob($this->fixture->products(1), false, 'Later job', new \DateTimeImmutable('+1 day', new \DateTimeZone('UTC')));
        $this->jobs->updateCounters($waiting, ['proposed' => 1]);
        $cancelled = $this->fixture->createJob($this->fixture->products(1), false, 'Cancelled job');
        $this->jobs->changeStatus($cancelled, JobStatus::Cancelled);

        $after = $counts->all();
        $collection = MagentoObjectManager::get()->create('MagoJobGridCollection');
        $collection->addFieldToFilter('admin_user_id', JobFixture::ADMIN_USER_ID);
        $collection->addFieldToFilter(Grid::VIEW_FIELD, ['eq' => JobView::Scheduled->value]);

        self::assertSame(1, $after[JobView::WaitingForApproval->value] - $before[JobView::WaitingForApproval->value]);
        self::assertSame(1, $after[JobView::Scheduled->value] - $before[JobView::Scheduled->value]);
        self::assertSame($before[JobView::Done->value], $after[JobView::Done->value]);
        self::assertSame(1, $after[JobView::Stopped->value] - $before[JobView::Stopped->value], 'A cancelled job has a chip too');
        self::assertSame(['Later job'], array_column($collection->getData(), 'title'));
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
