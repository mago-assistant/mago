<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Job;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Job\ItemOutcome;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Job\JobControl;
use MagoAssistant\Mago\Service\Job\JobGuard;
use MagoAssistant\Mago\Service\Job\JobStatusMessage;
use MagoAssistant\Mago\Service\Job\JobHandlerPool;
use MagoAssistant\Mago\Service\Job\JobPermission;
use MagoAssistant\Mago\Service\Job\JobRunner;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminsAuthorizationFactory;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChangeLog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobHandler;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeMonotonicClock;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use MagoAssistant\Mago\Test\Unit\Service\Docs\FakeLockManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStarter;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionCache;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JobRunnerTest extends TestCase
{
    private const ADMIN_USER_ID = 7;
    private const RESOURCE = 'Magento_Catalog::products';
    private const JOB_TYPE = 'fake_update';

    private FakeJobStore $store;
    private FakePermissionCache $permissionCache;
    private FakeChangeLog $changeLog;
    private FakeAdminsAuthorizationFactory $authorizations;
    private FakeMonotonicClock $clock;
    private FakeLockManager $lockManager;
    private ActingAdmin $actingAdmin;
    private FakeJobHandler $handler;

    protected function setUp(): void
    {
        $this->store = new FakeJobStore();
        $this->permissionCache = new FakePermissionCache();
        $this->changeLog = new FakeChangeLog();
        $this->authorizations = new FakeAdminsAuthorizationFactory([self::ADMIN_USER_ID => [self::RESOURCE]]);
        $this->clock = new FakeMonotonicClock();
        $this->lockManager = new FakeLockManager();
        $this->actingAdmin = new ActingAdmin();
        $this->handler = new FakeJobHandler($this->actingAdmin, [self::RESOURCE]);
    }

    #[Test]
    public function itAppliesEveryItemOfAQueuedJobAndCompletesIt(): void
    {
        $jobId = $this->queueJob(['SKU-1', 'SKU-2', 'SKU-3']);

        $this->runner()->run();

        self::assertSame(['SKU-1', 'SKU-2', 'SKU-3'], $this->handler->processed());
        self::assertSame(JobStatus::Completed, $this->store->getById($jobId)?->status);
        self::assertSame(['applied' => 3], $this->store->counters($jobId));
    }

    #[Test]
    public function itRunsEveryItemAsTheAdminWhoApprovedTheJobAndNobodyAfterwards(): void
    {
        $this->queueJob(['SKU-1', 'SKU-2']);

        $this->runner()->run();

        self::assertSame([self::ADMIN_USER_ID, self::ADMIN_USER_ID], $this->handler->actingAdmins());
        self::assertNull($this->actingAdmin->adminUserId());
    }

    #[Test]
    public function itRecordsEveryOutcomeWithTheApprovingAdminInTheChangeLog(): void
    {
        $jobId = $this->queueJob(['SKU-1', 'SKU-2']);
        $this->handler->givenItemFails('SKU-2', 'Price must be positive');

        $this->runner()->run();

        self::assertSame(
            [
                ['job' => $jobId, 'item' => 'SKU-1', 'admin' => self::ADMIN_USER_ID, 'status' => 'applied', 'changes' => 1],
                ['job' => $jobId, 'item' => 'SKU-2', 'admin' => self::ADMIN_USER_ID, 'status' => 'failed', 'changes' => 0],
            ],
            $this->changeLog->entries()
        );
    }

    #[Test]
    public function itCompletesWithAMessageWhenSomeItemsFail(): void
    {
        $jobId = $this->queueJob(['SKU-1', 'SKU-2']);
        $this->handler->givenItemFails('SKU-1', 'Price must be positive');

        $this->runner()->run();

        $job = $this->store->getById($jobId);
        self::assertSame(JobStatus::Completed, $job?->status);
        self::assertSame('1 product could not be changed.', $job->statusMessage);
        self::assertSame('Price must be positive', $this->store->itemMessage(1));
    }

    #[Test]
    public function itRecordsAnExceptionFromTheHandlerAsAFailedItemAndCarriesOn(): void
    {
        $jobId = $this->queueJob(['SKU-1', 'SKU-2']);
        $this->handler->givenItemThrows('SKU-1', new \RuntimeException('Deadlock on catalog_product_entity'));

        $this->runner()->run();

        self::assertSame(ItemStatus::Failed, $this->store->itemStatus(1));
        self::assertStringNotContainsString('Deadlock', $this->store->itemMessage(1));
        self::assertSame(ItemStatus::Applied, $this->store->itemStatus(2));
        self::assertSame(JobStatus::Completed, $this->store->getById($jobId)?->status);
    }

    #[Test]
    public function itMarksAnItemLeftRunningByAnInterruptedRunAsNeedingCheckingWithoutProcessingItAgain(): void
    {
        $this->queueJob(['SKU-1', 'SKU-2', 'SKU-3']);
        $this->store->saveOutcome(1, ItemOutcome::applied([]));
        $this->store->givenItemWasRunning(2);

        $this->runner()->run();

        self::assertSame(['SKU-3'], $this->handler->processed());
        self::assertSame(ItemStatus::Unverified, $this->store->itemStatus(2));
        self::assertSame('unverified', $this->changeLog->entries()[0]['status']);
    }

    #[Test]
    public function itPausesTheJobWithoutProcessingWhenTheAdminLostAPermission(): void
    {
        $jobId = $this->queueJob(['SKU-1']);
        $this->authorizations->givenAdminHolds(self::ADMIN_USER_ID, []);

        $this->runner()->run();

        $job = $this->store->getById($jobId);
        self::assertSame([], $this->handler->processed());
        self::assertSame(JobStatus::Paused, $job?->status);
        self::assertStringContainsString(self::RESOURCE, $job->statusMessage);
    }

    #[Test]
    public function itPausesTheJobWhenTheAdminWasDeactivated(): void
    {
        $jobId = $this->queueJob(['SKU-1']);
        $this->authorizations->givenAdminIsDeactivated(self::ADMIN_USER_ID);

        $this->runner()->run();

        self::assertSame([], $this->handler->processed());
        self::assertSame(JobStatus::Paused, $this->store->getById($jobId)?->status);
    }

    #[Test]
    public function itStopsWhenTheTimeBudgetIsSpentAndTheNextRunContinues(): void
    {
        $jobId = $this->queueJob(['SKU-1', 'SKU-2', 'SKU-3']);
        $this->handler->whileProcessing(fn () => $this->clock->advance(20));

        $this->runner()->run();

        self::assertSame(['SKU-1', 'SKU-2'], $this->handler->processed());
        self::assertSame(JobStatus::Running, $this->store->getById($jobId)?->status);

        $this->runner()->run();

        self::assertSame(['SKU-1', 'SKU-2', 'SKU-3'], $this->handler->processed());
        self::assertSame(JobStatus::Completed, $this->store->getById($jobId)?->status);
    }

    #[Test]
    public function aJobQueuedAfterABigOneGetsItsTurnAfterOneBatch(): void
    {
        $bigJobId = $this->queueJob(array_map(static fn (int $number): string => 'BIG-' . $number, range(1, JobRunner::BATCH_SIZE + 5)));
        $smallJobId = $this->queueJob(['SMALL-1']);

        $this->runner()->run();

        $processed = $this->handler->processed();
        self::assertSame('SMALL-1', $processed[JobRunner::BATCH_SIZE]);
        self::assertCount(JobRunner::BATCH_SIZE + 6, $processed);
        self::assertSame(JobStatus::Completed, $this->store->getById($bigJobId)?->status);
        self::assertSame(JobStatus::Completed, $this->store->getById($smallJobId)?->status);
    }

    #[Test]
    public function itStopsBeforeTheNextItemWhenAnAdminPausesTheJob(): void
    {
        $jobId = $this->queueJob(['SKU-1', 'SKU-2']);
        $control = new JobControl($this->store, $this->store, new JobStatusMessage(), new FakeJobStarter());
        $this->handler->whileProcessing(static fn () => $control->pause($jobId));

        $this->runner()->run();

        self::assertSame(['SKU-1'], $this->handler->processed());
        self::assertSame(JobStatus::Paused, $this->store->getById($jobId)?->status);
        self::assertSame(ItemStatus::Pending, $this->store->itemStatus(2));
    }

    #[Test]
    public function itDoesNothingWhenBackgroundJobsAreSwitchedOff(): void
    {
        $jobId = $this->queueJob(['SKU-1']);

        $this->runner(['mago/general/enabled' => '1', JobsConfig::XML_PATH_ENABLED => '0'])->run();

        self::assertSame([], $this->handler->processed());
        self::assertSame(JobStatus::Queued, $this->store->getById($jobId)?->status);
    }

    #[Test]
    public function itLeavesTheWorkToTheRunThatHoldsTheLock(): void
    {
        $this->queueJob(['SKU-1']);
        $this->lockManager->lock(JobRunner::LOCK_NAME);

        $this->runner()->run();

        self::assertSame([], $this->handler->processed());
    }

    #[Test]
    public function itFailsAJobWhoseTypeHasNoHandlerAndLeavesNoItemPending(): void
    {
        $jobId = $this->store->create(new NewJob('unknown_type', self::ADMIN_USER_ID, 'Unknown', [], [new NewJobItem('product', '1')]));

        $this->runner()->run();

        self::assertSame(JobStatus::Failed, $this->store->getById($jobId)?->status);
        self::assertStringContainsString('Nothing was changed.', $this->store->getById($jobId)->statusMessage);
        self::assertSame(ItemStatus::NotStarted, $this->store->itemStatus(1));
    }

    #[Test]
    public function itPausesAfterTheTestBatchOnceAndThenRunsTheRest(): void
    {
        $jobId = $this->queueJob(['A', 'B', 'C', 'D'], pauseAfterItems: 2);

        $this->runner()->run();

        self::assertSame(['A', 'B'], $this->handler->processed());
        self::assertSame(JobStatus::Paused, $this->store->getById($jobId)?->status);
        self::assertStringContainsString('The first 2 products are done. Check the results below. Click Resume to do the other 2', $this->store->getById($jobId)->statusMessage);

        (new JobControl($this->store, $this->store, new JobStatusMessage(), new FakeJobStarter()))->resume($jobId);
        $this->runner()->run();

        self::assertSame(['A', 'B', 'C', 'D'], $this->handler->processed());
        self::assertSame(JobStatus::Completed, $this->store->getById($jobId)?->status);
    }

    #[Test]
    public function itPausesWhenTheAiBudgetIsSpentAndGivesTheSameBudgetAgainOnResume(): void
    {
        $jobId = $this->queueJob(['A', 'B', 'C', 'D', 'E'], aiTokenBudget: 250);
        $this->handler->usingAiTokensPerItem(100);

        $this->runner()->run();

        self::assertSame(['A', 'B', 'C'], $this->handler->processed());
        self::assertSame(JobStatus::Paused, $this->store->getById($jobId)?->status);

        (new JobControl($this->store, $this->store, new JobStatusMessage(), new FakeJobStarter()))->resume($jobId);
        $this->runner()->run();

        self::assertSame(550, $this->store->getById($jobId)?->aiTokenBudget);
        self::assertSame(JobStatus::Completed, $this->store->getById($jobId)?->status);
    }

    #[Test]
    public function itPausesWhenMoreItemsFailThanTheJobAllows(): void
    {
        $skus = array_map(static fn (int $n): string => 'SKU-' . $n, range(1, 12));
        $jobId = $this->queueJob($skus, definition: [JobGuard::MAX_FAILURE_RATIO => 0.1]);
        $this->handler->givenItemFails('SKU-1', 'Too long')->givenItemFails('SKU-2', 'Too long');

        $this->runner()->run();

        self::assertCount(10, $this->handler->processed());
        self::assertSame(JobStatus::Paused, $this->store->getById($jobId)?->status);
        self::assertStringContainsString('2 of the first 10 products failed', $this->store->getById($jobId)->statusMessage);
    }

    #[Test]
    public function itRereadsTheOwnersPermissionsBeforeEveryBatch(): void
    {
        $this->queueJob(array_map(static fn (int $n): string => 'SKU-' . $n, range(1, 45)));

        $this->runner()->run();

        self::assertSame(4, $this->permissionCache->timesForgotten(), "3 batches of 20, and the check that finds nothing left");
    }

    #[Test]
    public function itCarriesOnAfterTheAdminResumesAJobThatStoppedOnFailures(): void
    {
        $skus = array_map(static fn (int $n): string => 'SKU-' . $n, range(1, 25));
        $jobId = $this->queueJob($skus, definition: [JobGuard::MAX_FAILURE_RATIO => 0.1]);
        $this->handler->givenItemFails('SKU-1', 'Too long')->givenItemFails('SKU-2', 'Too long');
        $this->runner()->run();

        (new JobControl($this->store, $this->store, new JobStatusMessage(), new FakeJobStarter()))->resume($jobId);
        $this->runner()->run();

        self::assertCount(25, $this->handler->processed());
        self::assertSame(JobStatus::Completed, $this->store->getById($jobId)?->status);
    }

    #[Test]
    public function itSavesEveryApprovedChangeBeforeItPausesOnTheSpentBudgetAgain(): void
    {
        $jobId = $this->queueJob(['A', 'B', 'C', 'D', 'E'], aiTokenBudget: 250);
        $this->handler->proposing()->usingAiTokensPerItem(100);
        $this->runner()->run();

        self::assertSame(3, (new JobControl($this->store, $this->store, new JobStatusMessage(), new FakeJobStarter()))->approveProposals($jobId));
        $this->runner()->run();

        self::assertSame(['applied' => 3, 'pending' => 2], $this->sorted($this->store->countByStatus($jobId)));
        self::assertSame(JobStatus::Paused, $this->store->getById($jobId)?->status);
        self::assertStringContainsString('AI spending limit', $this->store->getById($jobId)->statusMessage);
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

    #[Test]
    public function itWaitsForApprovalOfProposedChangesAndWritesThemOnceApproved(): void
    {
        $jobId = $this->queueJob(['A', 'B']);
        $this->handler->proposing();

        $this->runner()->run();

        self::assertSame(JobStatus::Paused, $this->store->getById($jobId)?->status);
        self::assertSame(['proposed' => 2], $this->store->countByStatus($jobId));
        self::assertSame(['meta_title' => 'Title A'], $this->store->itemPayload(1)['proposal']);
        self::assertSame([], $this->changeLog->entries());

        self::assertSame(2, (new JobControl($this->store, $this->store, new JobStatusMessage(), new FakeJobStarter()))->approveProposals($jobId));
        $this->runner()->run();

        self::assertSame(['applied' => 2], $this->store->countByStatus($jobId));
        self::assertSame(JobStatus::Completed, $this->store->getById($jobId)?->status);
    }

    /**
     * @param list<string> $skus
     * @param array<string, mixed> $definition
     */
    private function queueJob(array $skus, ?int $pauseAfterItems = null, ?int $aiTokenBudget = null, array $definition = ['field' => 'status']): int
    {
        return $this->store->create(new NewJob(
            self::JOB_TYPE,
            self::ADMIN_USER_ID,
            'Disable products',
            $definition,
            array_map(static fn (string $sku): NewJobItem => new NewJobItem('product', $sku), $skus),
            null,
            $pauseAfterItems,
            $aiTokenBudget
        ));
    }

    /**
     * @param array<string, string>|null $config
     */
    private function runner(?array $config = null): JobRunner
    {
        return new JobRunner(
            new JobsConfig(new FakeScopeConfig($config ?? [
                'mago/general/enabled' => '1',
                JobsConfig::XML_PATH_ENABLED => '1',
                JobsConfig::XML_PATH_TIME_BUDGET => '30',
            ])),
            $this->lockManager,
            $this->store,
            $this->store,
            new JobHandlerPool([self::JOB_TYPE => $this->handler]),
            new JobPermission($this->authorizations),
            $this->actingAdmin,
            $this->changeLog,
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic()),
            $this->clock,
            new JobGuard(),
            new JobStatusMessage(),
            new FakeJobStarter(),
            $this->permissionCache
        );
    }
}
