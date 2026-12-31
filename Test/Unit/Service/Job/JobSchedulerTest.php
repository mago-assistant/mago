<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Job;

use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;
use MagoAssistant\Mago\Service\Job\JobHandlerPool;
use MagoAssistant\Mago\Service\Job\JobPermission;
use MagoAssistant\Mago\Service\Job\JobRejectedException;
use MagoAssistant\Mago\Service\Job\JobScheduler;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminsAuthorizationFactory;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobHandler;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStarter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JobSchedulerTest extends TestCase
{
    private const ADMIN_USER_ID = 7;
    private const RESOURCE = 'Magento_Catalog::products';
    private const JOB_TYPE = 'fake_update';

    private FakeJobStore $store;
    private FakeJobStarter $starter;

    protected function setUp(): void
    {
        $this->store = new FakeJobStore();
        $this->starter = new FakeJobStarter();
    }

    #[Test]
    public function itQueuesAJobWithinTheLimit(): void
    {
        $jobId = $this->scheduler()->queue($this->newJob(3));

        self::assertSame(JobStatus::Queued, $this->store->getById($jobId)?->status);
        self::assertSame(['pending' => 3], $this->store->countByStatus($jobId));
        self::assertSame([$jobId], $this->starter->started());
    }

    #[Test]
    public function aJobForLaterWaitsUntilItsMomentAndIsThenStartedThroughTheQueue(): void
    {
        $startsAt = new \DateTimeImmutable('2026-12-21 06:00:00', new \DateTimeZone('UTC'));
        $jobId = $this->scheduler()->queue(new NewJob(
            self::JOB_TYPE,
            self::ADMIN_USER_ID,
            'Disable bags on Monday',
            [],
            [new NewJobItem('product', '1')],
            startsAt: $startsAt
        ));

        $this->store->at($startsAt->modify('-1 minute'));
        $this->scheduler()->startDueJobs();
        $beforeItsMoment = [$this->store->getById($jobId)?->status, $this->starter->started()];
        $this->store->at($startsAt);
        $this->scheduler()->startDueJobs();

        self::assertSame([JobStatus::Scheduled, []], $beforeItsMoment);
        self::assertSame(JobStatus::Queued, $this->store->getById($jobId)?->status);
        self::assertSame([$jobId], $this->starter->started());
    }

    #[Test]
    public function itDoesNotStartAJobThatWaitsForApproval(): void
    {
        $jobId = $this->scheduler()->queue(new NewJob(
            self::JOB_TYPE,
            self::ADMIN_USER_ID,
            'Sync a category',
            [],
            [new NewJobItem('product', '1')],
            null,
            null,
            null,
            true
        ));

        self::assertSame(JobStatus::Paused, $this->store->getById($jobId)?->status);
        self::assertSame([], $this->starter->started());
    }

    #[Test]
    public function itRefusesAJobWithMoreItemsThanTheLimitAndNamesBoth(): void
    {
        $this->expectException(JobRejectedException::class);
        $this->expectExceptionMessage('covers 4 items, more than the limit of 3 per job');

        $this->scheduler(maxItemsWithoutAi: '3')->queue($this->newJob(4));
    }

    #[Test]
    public function aJobWhereTheAiWorksOnEveryItemHasItsOwnLowerLimit(): void
    {
        $this->expectException(JobRejectedException::class);
        $this->expectExceptionMessage('covers 4 items, more than the limit of 3 per job');

        $this->scheduler(maxItems: '3', maxItemsWithoutAi: '10')->queue($this->newJob(4, 1000));
    }

    #[Test]
    public function aJobWithoutAiMayCoverMoreItemsThanTheAiLimit(): void
    {
        $jobId = $this->scheduler(maxItems: '3', maxItemsWithoutAi: '10')->queue($this->newJob(4));

        self::assertCount(4, $this->store->itemsWithStatus($jobId, ItemStatus::Pending, 10));
    }

    #[Test]
    public function itRefusesAnEmptySelection(): void
    {
        $this->expectException(JobRejectedException::class);
        $this->expectExceptionMessage('The selection is empty');

        $this->scheduler()->queue($this->newJob(0));
    }

    #[Test]
    public function itRefusesAJobWhenBackgroundJobsAreSwitchedOff(): void
    {
        $this->expectException(JobRejectedException::class);
        $this->expectExceptionMessage('switched off');

        $this->scheduler(isEnabled: false)->queue($this->newJob(1));
    }

    #[Test]
    public function itRefusesAJobTypeWithoutAHandler(): void
    {
        $this->expectException(JobRejectedException::class);
        $this->expectExceptionMessage('no handler for jobs of type "other"');

        $this->scheduler()->queue(new NewJob('other', self::ADMIN_USER_ID, 'Other', [], [new NewJobItem('product', '1')]));
    }

    #[Test]
    public function itRefusesAJobTheApprovingAdminMayNotRun(): void
    {
        $this->expectException(JobRejectedException::class);
        $this->expectExceptionMessage(self::RESOURCE);

        $this->scheduler(resources: [])->queue($this->newJob(1));
    }

    #[Test]
    public function itUsesADefaultLimitOfOneHundredItemsWhenTheAiWritesAndAThousandOtherwise(): void
    {
        $this->expectException(JobRejectedException::class);
        $this->expectExceptionMessage('limit of 100 per job');
        $this->scheduler(maxItems: null, maxItemsWithoutAi: null)->queue($this->newJob(1000));

        $this->scheduler(maxItems: null, maxItemsWithoutAi: null)->queue($this->newJob(101, 1000));
    }

    private function newJob(int $itemCount, ?int $aiTokenBudget = null): NewJob
    {
        return new NewJob(
            self::JOB_TYPE,
            self::ADMIN_USER_ID,
            'Disable products',
            [],
            array_map(static fn (int $id): NewJobItem => new NewJobItem('product', (string)$id), $itemCount === 0 ? [] : range(1, $itemCount)),
            null,
            null,
            $aiTokenBudget
        );
    }

    /**
     * @param list<string> $resources
     */
    private function scheduler(?string $maxItems = '50', bool $isEnabled = true, array $resources = [self::RESOURCE], ?string $maxItemsWithoutAi = '50'): JobScheduler
    {
        $config = array_filter([
            'mago/general/enabled' => '1',
            JobsConfig::XML_PATH_ENABLED => $isEnabled ? '1' : '0',
            JobsConfig::XML_PATH_MAX_ITEMS => $maxItems,
            JobsConfig::XML_PATH_MAX_ITEMS_WITHOUT_AI => $maxItemsWithoutAi,
        ], static fn (?string $value): bool => $value !== null);

        return new JobScheduler(
            new JobsConfig(new FakeScopeConfig($config)),
            new JobHandlerPool([self::JOB_TYPE => new FakeJobHandler(new ActingAdmin(), [self::RESOURCE])]),
            new JobPermission(new FakeAdminsAuthorizationFactory([self::ADMIN_USER_ID => $resources])),
            $this->store,
            $this->starter
        );
    }
}
