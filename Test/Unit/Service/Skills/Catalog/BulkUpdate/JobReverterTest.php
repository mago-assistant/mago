<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangedSince;
use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Model\ChangeLog\AppliedChange;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;
use MagoAssistant\Mago\Service\Job\JobHandlerPool;
use MagoAssistant\Mago\Service\Job\JobPermission;
use MagoAssistant\Mago\Service\Job\JobScheduler;
use MagoAssistant\Mago\Service\Job\JobSummary;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\JobReverter;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\StoreValueClearer;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminsAuthorizationFactory;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAppliedChanges;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobHandler;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStarter;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreValues;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeUndoJobs;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JobReverterTest extends TestCase
{
    private const ADMIN_USER_ID = 7;
    private const JOB_ID = 12;

    private FakeJobStore $store;
    private FakeAppliedChanges $applied;
    private FakeJobStarter $starter;
    private FakeProductCatalog $catalog;
    private FakeStoreValues $storeValues;

    protected function setUp(): void
    {
        $this->storeValues = new FakeStoreValues();
        $this->catalog = (new FakeProductCatalog())
            ->withProduct(1, 'BAG-1', ['status' => '2'])
            ->withProduct(2, 'BAG-2', ['status' => '2'], [3]);
        $this->store = new FakeJobStore();
        $this->applied = new FakeAppliedChanges();
        $this->starter = new FakeJobStarter();
    }

    #[Test]
    public function itProposesTheValuesFromBeforeAndStartsNothing(): void
    {
        $this->applied
            ->withChange(self::JOB_ID, new AppliedChange('1', 'BAG-1', 0, [new FieldChange('status', '1', '2')]))
            ->withChange(self::JOB_ID, new AppliedChange('2', 'BAG-2', 1, [new FieldChange('categories', '3,7', '3')]));

        $jobId = $this->reverter()->revert($this->finishedJob(), self::ADMIN_USER_ID);

        $job = $this->store->getById($jobId);
        $items = $this->store->itemsWithStatus($jobId, ItemStatus::Proposed, 10);
        self::assertSame(JobStatus::Paused, $job?->status);
        self::assertSame('Undo job #12: Disable bags', $job->title);
        self::assertSame(self::JOB_ID, $job->definition[ProductUpdateJobHandler::REVERT_OF]);
        self::assertSame(['status' => '1'], $items[0]->payload[ProductUpdateJobHandler::REVERT_VALUES]);
        self::assertSame([['field' => 'status', 'old' => '2', 'new' => '1']], $items[0]->payload['proposed_changes']);
        self::assertSame([['field' => 'status', 'old' => '1', 'new' => '2']], $items[0]->payload[ProductUpdateJobHandler::REVERT_EXPECTED]);
        self::assertSame(['mode' => 'replace', 'category_ids' => [3, 7]], $items[1]->payload[ProductUpdateJobHandler::ITEM_CATEGORIES]);
        self::assertSame(1, $items[1]->payload[ProductUpdateJobHandler::ITEM_STORE_ID]);
        self::assertSame([], $this->starter->started());
    }

    #[Test]
    public function itLeavesOutTierPricesAndSaysForWhichProducts(): void
    {
        $this->applied
            ->withChange(self::JOB_ID, new AppliedChange('1', 'BAG-1', 0, [new FieldChange('tier_price', '2 for 9.00', '2 for 8.00')]))
            ->withChange(self::JOB_ID, new AppliedChange('2', 'BAG-2', 0, [new FieldChange('status', '1', '2')]));

        $jobId = $this->reverter()->revert($this->finishedJob(), self::ADMIN_USER_ID);

        self::assertCount(1, $this->store->itemsWithStatus($jobId, ItemStatus::Proposed, 10));
        self::assertStringContainsString('change them by hand for BAG-1', implode(' ', $this->store->getById($jobId)?->definition[JobSummary::KEY] ?? []));
    }

    #[Test]
    public function itLeavesOutAProductThatWasChangedAgainSinceTheJob(): void
    {
        $this->applied
            ->withChange(self::JOB_ID, new AppliedChange('1', 'BAG-1', 0, [new FieldChange('status', '1', '2')]))
            ->withChange(self::JOB_ID, new AppliedChange('2', 'BAG-2', 0, [new FieldChange('categories', '3,7', '7')]));

        $jobId = $this->reverter()->revert($this->finishedJob(), self::ADMIN_USER_ID);

        self::assertSame(['1'], array_map(static fn ($item): string => $item->entityRef, $this->store->itemsWithStatus($jobId, ItemStatus::Proposed, 10)));
        self::assertStringContainsString(
            'Left out because they were changed again after job #12: BAG-2',
            implode(' ', $this->store->getById($jobId)?->definition[JobSummary::KEY] ?? [])
        );
    }

    #[Test]
    public function itPutsBackRemovedStoreViewValuesAndUnpinsInheritedOnes(): void
    {
        $this->applied->withChange(self::JOB_ID, new AppliedChange('1', 'BAG-1', 0, [
            new FieldChange('meta_keyword', 'tas', null, 4),
            new FieldChange('status', '1', '2', 5, true),
        ]));

        $jobId = $this->reverter()->revert($this->finishedJob(), self::ADMIN_USER_ID);

        $item = $this->store->itemsWithStatus($jobId, ItemStatus::Proposed, 1)[0];
        self::assertSame(
            [['attribute' => 'meta_keyword', 'store_id' => 4, 'value' => 'tas'], ['attribute' => 'status', 'store_id' => 5, 'value' => null]],
            $item->payload[StoreValueClearer::STORE_WRITES]
        );
        self::assertArrayNotHasKey(ProductUpdateJobHandler::REVERT_VALUES, $item->payload);
        self::assertSame(
            [
                ['field' => 'meta_keyword', 'old' => null, 'new' => 'tas', 'store_id' => 4],
                ['field' => 'status', 'old' => '2', 'new' => null, 'store_id' => 5],
            ],
            $item->payload['proposed_changes']
        );
    }

    #[Test]
    public function aRemovedStoreViewValueThatCameBackCountsAsChangedAgain(): void
    {
        $this->storeValues->withStoreValue(1, 'meta_keyword', 'Nederlands (nl)', 4, 'nieuw');
        $this->applied->withChange(self::JOB_ID, new AppliedChange('1', 'BAG-1', 0, [new FieldChange('meta_keyword', 'tas', null, 4)]));

        $this->expectException(BulkUpdateException::class);
        $this->expectExceptionMessage('was changed again since');

        $this->reverter()->revert($this->finishedJob(), self::ADMIN_USER_ID);
    }

    #[Test]
    public function itFindsTheUndoJobThatStillWaitsSoItIsNotMadeTwice(): void
    {
        $this->applied->withChange(self::JOB_ID, new AppliedChange('1', 'BAG-1', 0, [new FieldChange('status', '1', '2')]));
        $before = $this->reverter()->openUndoJob($this->finishedJob());

        $undoJobId = $this->reverter()->revert($this->finishedJob(), self::ADMIN_USER_ID);

        self::assertNull($before);
        self::assertSame($undoJobId, $this->reverter()->openUndoJob($this->finishedJob()));
    }

    #[Test]
    public function itRefusesWhenEveryProductWasChangedAgain(): void
    {
        $this->applied->withChange(self::JOB_ID, new AppliedChange('1', 'BAG-1', 0, [new FieldChange('status', '2', '1')]));

        $this->expectException(BulkUpdateException::class);
        $this->expectExceptionMessage('was changed again since');

        $this->reverter()->revert($this->finishedJob(), self::ADMIN_USER_ID);
    }

    #[Test]
    public function itRefusesAJobThatSavedNothingToPutBack(): void
    {
        $this->expectException(BulkUpdateException::class);

        $this->reverter()->revert($this->finishedJob(), self::ADMIN_USER_ID);
    }

    #[Test]
    public function itOnlyUndoesAFinishedProductUpdate(): void
    {
        $running = new Job(self::JOB_ID, ProductUpdateJobHandler::TYPE, self::ADMIN_USER_ID, null, 'Disable bags', [], JobStatus::Running, '');

        self::assertFalse($this->reverter()->canRevert($running));
        self::assertTrue($this->reverter()->canRevert($this->finishedJob()));
    }

    #[Test]
    public function undoingAnUndoNamesWhatWasChangedFirstWithoutNestingTitles(): void
    {
        $this->applied->withChange(self::JOB_ID, new AppliedChange('1', 'BAG-1', 0, [new FieldChange('status', '1', '2')]));

        $jobId = $this->reverter()->revert($this->finishedJob('Undo job #11: Disable bags'), self::ADMIN_USER_ID);

        self::assertSame('Undo job #12: Disable bags', $this->store->getById($jobId)?->title);
    }

    private function finishedJob(string $title = 'Disable bags'): Job
    {
        return new Job(self::JOB_ID, ProductUpdateJobHandler::TYPE, self::ADMIN_USER_ID, null, $title, [], JobStatus::Completed, '');
    }

    private function reverter(): JobReverter
    {
        return new JobReverter($this->applied, new JobScheduler(
            new JobsConfig(new FakeScopeConfig(['mago/general/enabled' => '1', JobsConfig::XML_PATH_ENABLED => '1'])),
            new JobHandlerPool([ProductUpdateJobHandler::TYPE => new FakeJobHandler(new ActingAdmin(), ['Magento_Catalog::products'])]),
            new JobPermission(new FakeAdminsAuthorizationFactory([self::ADMIN_USER_ID => ['Magento_Catalog::products']])),
            $this->store,
            $this->starter
        ), new ChangedSince($this->catalog, $this->storeValues), new FakeUndoJobs($this->store));
    }
}
