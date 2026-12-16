<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Automation\Handler;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationException;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Model\Config\AutomationsConfig;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;
use MagoAssistant\Mago\Service\Automation\Handler\CategorySyncHandler;
use MagoAssistant\Mago\Service\Automation\Handler\HealthCheckHandler;
use MagoAssistant\Mago\Service\Automation\Handler\ProductTable;
use MagoAssistant\Mago\Service\Automation\Handler\ProductWatchHandler;
use MagoAssistant\Mago\Service\Automation\Handler\UnattendedChanges;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\UpdatePlanner;
use MagoAssistant\Mago\Service\Job\JobHandlerPool;
use MagoAssistant\Mago\Service\Job\JobPermission;
use MagoAssistant\Mago\Service\Job\JobScheduler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeDescriber;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeLabels;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\SelectionDescriber;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminsAuthorizationFactory;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAttributeCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeCategoryNames;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeCategoryProducts;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeClock;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeHealthProbe;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobHandler;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStore;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductSelector;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeJobStarter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The automations that act on products and on the health of the store, without the AI
 */
final class RuleHandlersTest extends TestCase
{
    private ?FakeClock $clock = null;

    private const ADMIN_USER_ID = 7;

    private FakeProductSelector $selector;
    private FakeProductCatalog $catalog;
    private FakeJobStore $jobs;
    private ChangeLabels $labels;

    protected function setUp(): void
    {
        $this->selector = new FakeProductSelector([1, 2]);
        $this->catalog = new FakeProductCatalog();
        foreach (range(1, 60) as $productId) {
            $this->catalog->withProduct($productId, 'SKU-' . $productId, ['status' => '1']);
        }
        $this->jobs = new FakeJobStore();
        $this->labels = new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames([4 => 'Bags', 9 => 'Bestsellers']), new FakeStoreManager());
    }

    #[Test]
    public function aWatchStartsWithWhatMatchesAlreadyAndReportsOnlyNewMatchesAfterwards(): void
    {
        $handler = $this->productWatch();
        $automation = $this->automation(ProductWatchHandler::TYPE, ['selection' => ['max_qty' => 0], 'on_match' => 'notify']);

        $first = $handler->run($automation);
        $this->selector->givenMatches([1, 2, 3]);
        $second = $handler->run($this->withState($automation, (array)$first->state));
        $this->selector->givenMatches([1, 2, 3]);
        $third = $handler->run($this->withState($automation, (array)$second->state));

        self::assertStringStartsWith('Started watching products that are out of stock (0 or less). 2 products match right now', $first->summary);
        self::assertStringNotContainsString('SKU-1', (string)$first->message);
        self::assertSame('1 product newly matches: SKU-3 Product SKU-3', $second->summary);
        self::assertStringContainsString('SKU-3', (string)$second->message);
        self::assertStringNotContainsString('SKU-1"', (string)$second->message);
        self::assertSame(RunStatus::NothingToDo, $third->status);
        self::assertFalse($third->hasMessage());
    }

    #[Test]
    public function aWatchReportsAProductAgainWhenItMatchesAgainAfterItStopped(): void
    {
        $handler = $this->productWatch();
        $automation = $this->withState(
            $this->automation(ProductWatchHandler::TYPE, ['selection' => ['max_qty' => 0], 'on_match' => 'notify']),
            ['matching' => [1]]
        );
        $this->selector->givenMatches([2]);

        $afterRestock = $handler->run($automation);
        $this->selector->givenMatches([1, 2]);
        $soldOutAgain = $handler->run($this->withState($automation, (array)$afterRestock->state));

        self::assertStringContainsString('SKU-1"', (string)$soldOutAgain->message);
    }

    #[Test]
    public function aDailyDigestCollectsNewMatchesAndReportsThoseStillMatchingOnceADay(): void
    {
        $this->clock = new FakeClock('2026-12-15 12:00:00');
        $handler = $this->productWatch();
        $automation = $this->withState(
            $this->automation(ProductWatchHandler::TYPE, ['selection' => ['max_qty' => 0], 'on_match' => 'notify', 'digest' => 'daily']),
            ['matching' => [1]]
        );

        $this->selector->givenMatches([1, 2]);
        $first = $handler->run($automation);
        $this->clock->moveTo('2026-12-15 14:00:00');
        $this->selector->givenMatches([1, 2, 3, 4]);
        $quiet = $handler->run($this->withState($automation, (array)$first->state));
        $this->clock->moveTo('2026-12-15 18:00:00');
        $this->selector->givenMatches([1, 2, 3]);
        $stillQuiet = $handler->run($this->withState($automation, (array)$quiet->state));
        $this->clock->moveTo('2026-12-16 12:30:00');
        $digest = $handler->run($this->withState($automation, (array)$stillQuiet->state));

        self::assertStringContainsString('SKU-2', (string)$first->message);
        self::assertFalse($quiet->hasMessage());
        self::assertSame('2 products wait for the daily summary.', $quiet->summary);
        self::assertSame('1 product waits for the daily summary.', $stillQuiet->summary);
        self::assertSame('1 product newly matches: SKU-3 Product SKU-3', $digest->summary);
    }

    #[Test]
    public function aDigestOnlyGoesWithReporting(): void
    {
        $this->expectException(AutomationException::class);

        $this->productWatch()->normalise([
            'selection' => ['max_qty' => 0],
            'on_match' => 'update',
            'change' => ['set_values' => ['status' => 'Disabled']],
            'digest' => 'daily',
        ]);
    }

    #[Test]
    public function aWatchQueuesAJobForTheNewMatchesAsItsOwner(): void
    {
        $result = $this->productWatch()->run($this->automation(ProductWatchHandler::TYPE, [
            'selection' => ['max_qty' => 0],
            'on_match' => 'update',
            'change' => ['set_values' => ['status' => 'Disabled']],
        ]));

        $job = $this->jobs->getById((int)$result->jobId);
        self::assertSame(RunStatus::Succeeded, $result->status);
        self::assertSame(self::ADMIN_USER_ID, $job?->adminUserId);
        self::assertSame(['set_values' => ['status' => '2'], 'store_id' => 0], $job->definition['change']);
        self::assertSame(['pending' => 2], $this->jobs->countByStatus($job->id));
        self::assertStringContainsString('Status = Disabled', (string)$result->message);
    }

    #[Test]
    public function aWatchLetsTheAdminApproveTheChangesWhenTooManyProductsWouldChange(): void
    {
        $this->selector->givenMatches([1, 2, 3]);

        $result = $this->productWatch()->run($this->automation(ProductWatchHandler::TYPE, [
            'selection' => ['max_qty' => 0],
            'on_match' => 'update',
            'change' => ['set_values' => ['status' => 'Disabled']],
        ]));

        self::assertSame(RunStatus::WaitingForApproval, $result->status);
        self::assertFalse($result->shouldPause);
        self::assertStringContainsString('3 products newly match, more than the 2 one run changes on its own', $result->summary);
        self::assertSame(['proposed' => 3], $this->jobs->countByStatus((int)$result->jobId));
        self::assertSame(
            [['field' => 'status', 'old' => '1', 'new' => '2']],
            $this->jobs->itemPayload(1)['proposed_changes']
        );
        self::assertSame('1', $this->catalog->value(1, 'status'));
    }

    #[Test]
    public function aWatchRefusesAChangeThatCannotBeMade(): void
    {
        $this->expectException(AutomationException::class);
        $this->expectExceptionMessage('"Purple" is not an option of color');

        $this->productWatch()->normalise(['selection' => ['max_qty' => 0], 'on_match' => 'update', 'change' => ['set_values' => ['color' => 'Purple']]]);
    }

    #[Test]
    public function aWatchNeedsTheSalesPermissionToWatchTopSellers(): void
    {
        self::assertContains(
            'Magento_Sales::sales',
            $this->productWatch()->getRequiredAclResources(['selection' => ['top_sellers' => ['limit' => 5]], 'on_match' => 'notify'])
        );
    }

    #[Test]
    public function aCategorySyncAddsTheProductsThatJoinedAndRemovesTheOnesThatLeft(): void
    {
        $this->selector->givenMatches([1, 2, 3]);

        $result = $this->categorySync([9 => [2, 3, 4]])->run(
            $this->automation(CategorySyncHandler::TYPE, ['category_id' => 9, 'selection' => ['top_sellers' => ['limit' => 3]]])
        );
        $preview = $this->categorySync([9 => [2, 3, 4]])->preview(['category_id' => 9, 'selection' => ['top_sellers' => ['limit' => 3]]]);

        $job = $this->jobs->getById((int)$result->jobId);
        self::assertSame('Adding 1 product and removing 1 product in job #1.', $result->summary);
        self::assertSame('add', $this->jobs->itemPayload(1)['categories']['mode']);
        self::assertSame('remove', $this->jobs->itemPayload(2)['categories']['mode']);
        self::assertSame(['SKU-1', 'SKU-4'], [$this->jobs->itemLabel(1), $this->jobs->itemLabel(2)]);
        self::assertSame(self::ADMIN_USER_ID, $job?->adminUserId);
        self::assertTrue($job->definition[ProductUpdateJobHandler::USES_SALES_DATA] ?? false, 'Approving needs the sales permission');
        self::assertSame('Warning: right now the first run would remove 1 product from Bestsellers and add 1 product. Only the selected products stay in it.', $preview);
    }

    #[Test]
    public function aCategorySyncChangesNothingWhenTheSelectionIsLargerThanItCanKeep(): void
    {
        $this->selector->givenMatches(range(1, 1001));

        $result = $this->categorySync([9 => [2, 3, 4]])->run(
            $this->automation(CategorySyncHandler::TYPE, ['category_id' => 9, 'selection' => ['category_ids' => [3]]])
        );

        self::assertSame(RunStatus::NeedsAttention, $result->status);
        self::assertTrue($result->shouldPause);
        self::assertStringStartsWith('The selection holds 1,001 products, more than the 1,000', $result->summary);
        self::assertNull($result->jobId);
    }

    #[Test]
    public function aCategorySyncOrWatchOverItsLimitIsRefusedBeforeTheCard(): void
    {
        $this->selector->givenMatches(range(1, 5001));

        try {
            $this->categorySync([9 => []])->normalise(['category_id' => 9, 'selection' => ['category_ids' => [3]]]);
            self::fail('A category sync over 1,000 products is refused');
        } catch (AutomationException $exception) {
            self::assertStringStartsWith('This selects 5,001 products, more than the 1,000', $exception->getMessage());
        }
        $this->expectExceptionMessage('5,001 products match right now, more than the 5,000');
        $this->productWatch()->normalise(['selection' => ['max_qty' => 0], 'on_match' => 'notify']);
    }

    #[Test]
    public function aWatchChangesAndReportsNothingWhenMoreProductsMatchThanItFollows(): void
    {
        $this->selector->givenMatches(range(1, 5001));

        $result = $this->productWatch()->run($this->automation(ProductWatchHandler::TYPE, ['selection' => ['max_qty' => 0], 'on_match' => 'notify']));

        self::assertSame(RunStatus::NeedsAttention, $result->status);
        self::assertTrue($result->shouldPause);
        self::assertStringStartsWith('5,001 products match, more than the 5,000', $result->summary);
    }

    #[Test]
    public function aCategorySyncWaitsForApprovalOfALargeChangeAndDoesNotAskTwice(): void
    {
        $this->selector->givenMatches([1, 2, 3]);
        $handler = $this->categorySync([9 => [4, 5]]);
        $automation = $this->automation(CategorySyncHandler::TYPE, ['category_id' => 9, 'selection' => ['max_qty' => 0]]);

        $first = $handler->run($automation);
        $second = $handler->run($this->withState($automation, (array)$first->state));

        self::assertSame(RunStatus::WaitingForApproval, $first->status);
        self::assertSame(['proposed' => 5], $this->jobs->countByStatus((int)$first->jobId));
        self::assertSame('Still waiting for your approval in job #1.', $second->summary);
        self::assertStringContainsString('so the first run asks you to approve those changes', $handler->preview($automation->definition));
    }

    #[Test]
    public function aCategorySyncStaysQuietWhenTheCategoryIsRight(): void
    {
        $this->selector->givenMatches([2, 3]);

        $result = $this->categorySync([9 => [2, 3]])->run(
            $this->automation(CategorySyncHandler::TYPE, ['category_id' => 9, 'selection' => ['max_qty' => 5]])
        );

        self::assertSame(RunStatus::NothingToDo, $result->status);
        self::assertNull($result->jobId);
    }

    #[Test]
    public function aCategorySyncNeverEmptiesTheCategoryAndSaysSoOnce(): void
    {
        $this->selector->givenMatches([]);
        $handler = $this->categorySync([9 => [2, 3]]);
        $automation = $this->automation(CategorySyncHandler::TYPE, ['category_id' => 9, 'selection' => ['top_sellers' => ['limit' => 3]]]);

        $first = $handler->run($automation);
        $second = $handler->run($this->withState($automation, (array)$first->state));

        self::assertSame(RunStatus::NeedsAttention, $first->status);
        self::assertNull($first->jobId);
        self::assertStringContainsString('would end up empty. Nothing was changed.', $first->summary);
        self::assertTrue($first->hasMessage());
        self::assertSame(RunStatus::StillFailing, $second->status);
        self::assertFalse($second->hasMessage());
        self::assertStringStartsWith('Warning: right now no product matches the selection', $handler->preview($automation->definition));
    }

    #[Test]
    public function aCategorySyncRefusesACategoryThatDoesNotExist(): void
    {
        $this->expectException(AutomationException::class);

        $this->categorySync([9 => []])->normalise(['category_id' => 12, 'selection' => ['max_qty' => 0]]);
    }

    #[Test]
    public function aHealthCheckSpeaksUpWhenACheckStartsFailingAndOnceMoreWhenItRecovers(): void
    {
        $probe = new FakeHealthProbe();
        $handler = new HealthCheckHandler($probe, new FakeClock());
        $automation = $this->automation(HealthCheckHandler::TYPE, $handler->normalise(['checks' => [
            ['type' => 'cron_job', 'job_code' => 'reviews_import', 'max_hours' => 24],
            ['type' => 'new_records', 'records' => 'orders', 'max_hours' => 12],
        ]]));

        $healthy = $handler->run($automation);
        $probe->givenFailing('cron_job:reviews_import', 'The cron job reviews_import has not succeeded since yesterday.');
        $failing = $handler->run($this->withState($automation, (array)$healthy->state));
        $stillFailing = $handler->run($this->withState($automation, (array)$failing->state));
        $probe->givenPassing('cron_job:reviews_import');
        $recovered = $handler->run($this->withState($automation, (array)$stillFailing->state));

        self::assertFalse($healthy->hasMessage());
        self::assertSame(RunStatus::NeedsAttention, $failing->status);
        self::assertStringContainsString('reviews_import has not succeeded', (string)$failing->message);
        self::assertFalse($stillFailing->hasMessage());
        self::assertSame(RunStatus::StillFailing, $stillFailing->status);
        self::assertStringContainsString('reviews_import has not succeeded', $stillFailing->summary);
        self::assertSame('Working again: the cron job reviews_import.', $recovered->summary);
        self::assertStringContainsString('reviews_import has not succeeded', $failing->summary);
    }

    #[Test]
    public function aHealthCheckNeedsThePermissionsOfWhatItReads(): void
    {
        $handler = new HealthCheckHandler(new FakeHealthProbe(), new FakeClock());

        self::assertSame(
            ['Magento_Config::dev', 'Magento_Review::reviews_all'],
            $handler->getRequiredAclResources(['checks' => [
                ['type' => 'cron_job', 'job_code' => 'x', 'max_hours' => 1],
                ['type' => 'new_records', 'records' => 'reviews', 'max_hours' => 1],
            ]])
        );
    }

    private function productWatch(): ProductWatchHandler
    {
        return new ProductWatchHandler(
            $this->selector,
            new AttributeValues(new FakeAttributeCatalog()),
            new SelectionDescriber($this->labels),
            new ChangeDescriber($this->labels),
            new ProductTable($this->catalog),
            $this->unattendedChanges(),
            $this->clock ??= new FakeClock()
        );
    }

    private function unattendedChanges(): UnattendedChanges
    {
        return new UnattendedChanges(
            $this->jobScheduler(),
            $this->jobs,
            $this->jobs,
            new UpdatePlanner($this->catalog),
            $this->catalog,
            new AutomationsConfig(new FakeScopeConfig([AutomationsConfig::XML_PATH_MAX_CHANGES_PER_RUN => '2']))
        );
    }

    /**
     * @param array<int, list<int>> $categories
     */
    private function categorySync(array $categories): CategorySyncHandler
    {
        return new CategorySyncHandler(
            $this->selector,
            new FakeCategoryProducts($categories),
            new SelectionDescriber($this->labels),
            $this->labels,
            new ProductTable($this->catalog),
            $this->unattendedChanges()
        );
    }

    private function jobScheduler(): JobScheduler
    {
        return new JobScheduler(
            new JobsConfig(new FakeScopeConfig(['mago/general/enabled' => '1', JobsConfig::XML_PATH_ENABLED => '1'])),
            new JobHandlerPool([ProductUpdateJobHandler::TYPE => new FakeJobHandler(new ActingAdmin(), [ProductUpdateJobHandler::ACL_PRODUCTS])]),
            new JobPermission(new FakeAdminsAuthorizationFactory([self::ADMIN_USER_ID => [ProductUpdateJobHandler::ACL_PRODUCTS]])),
            $this->jobs,
            new FakeJobStarter()
        );
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function automation(string $type, array $definition): Automation
    {
        return new Automation(
            5,
            self::ADMIN_USER_ID,
            'Sold out watch',
            $type,
            $definition,
            Schedule::fromArray(['frequency' => Schedule::EVERY_MINUTES, 'interval_minutes' => 15]),
            Recipients::fromArray([]),
            [],
            AutomationStatus::Active,
            ''
        );
    }

    /**
     * @param array<string, mixed> $state
     */
    private function withState(Automation $automation, array $state): Automation
    {
        return new Automation(
            $automation->id,
            $automation->adminUserId,
            $automation->name,
            $automation->type,
            $automation->definition,
            $automation->schedule,
            $automation->recipients,
            $state,
            $automation->status,
            ''
        );
    }
}
