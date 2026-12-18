<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\FieldChange;
use MagoAssistant\Mago\Api\Job\ItemStatus;
use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Api\Job\JobItem;
use MagoAssistant\Mago\Api\Job\JobStatus;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductUpdateJobHandler;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TextGenerationStep;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TierPrice;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\UpdatePlanner;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\UpdatePreparer;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductFacts;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeTextWriter;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAttributeCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductCatalog;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\StoreValueClearer;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeLabels;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangedSince;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeCategoryNames;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;

final class ProductUpdateJobHandlerTest extends TestCase
{
    private FakeProductCatalog $catalog;
    private ProductUpdateJobHandler $handler;
    private FakeStoreValues $storeValues;

    protected function setUp(): void
    {
        $this->catalog = (new FakeProductCatalog())
            ->withProduct(1, 'BAG-1', ['price' => '19.95', 'special_price' => null, 'status' => '1'], [3])
            ->withProduct(2, 'BAG-2', ['price' => null, 'status' => '2'], [3, 7]);
        $attributeValues = new AttributeValues(new FakeAttributeCatalog());
        $planner = new UpdatePlanner($this->catalog);
        $this->storeValues = new FakeStoreValues();
        $clearer = new StoreValueClearer($this->storeValues, $this->catalog, new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager()));
        $this->handler = new ProductUpdateJobHandler(
            $attributeValues,
            $planner,
            $this->catalog,
            new TextGenerationStep($attributeValues, $this->catalog, $planner, new FakeProductFacts(), new FakeTextWriter(), $clearer),
            $clearer,
            new ChangedSince($this->catalog, $this->storeValues)
        );
    }

    #[Test]
    public function itWritesTheChangeAndReportsTheValuesBeforeAndAfter(): void
    {
        $outcome = $this->handler->processItem(
            $this->job(['adjust_price' => ['attribute' => 'special_price', 'based_on' => 'price', 'percent' => -10]]),
            $this->item(1)
        );

        self::assertSame(ItemStatus::Applied, $outcome->status);
        self::assertSame(
            [['field' => 'special_price', 'old' => null, 'new' => '17.96']],
            array_map(static fn (FieldChange $change): array => $change->toArray(), $outcome->changes)
        );
        self::assertSame('17.96', $this->catalog->value(1, 'special_price'));
    }

    #[Test]
    public function itWritesInTheStoreScopeOfTheChange(): void
    {
        $this->handler->processItem($this->job(['set_values' => ['status' => 'Disabled'], 'store_id' => 2]), $this->item(1));

        self::assertSame([['product' => 1, 'values' => ['status' => '2'], 'store' => 2]], $this->catalog->attributeWrites());
    }

    #[Test]
    public function itSkipsAProductThatAlreadyHasTheNewValuesWithoutWriting(): void
    {
        $outcome = $this->handler->processItem($this->job(['set_values' => ['status' => 'Disabled']]), $this->item(2));

        self::assertSame(ItemStatus::Skipped, $outcome->status);
        self::assertSame([], $this->catalog->attributeWrites());
    }

    #[Test]
    public function itSkipsTheWholeChangeWhenTheBasePriceIsMissing(): void
    {
        $outcome = $this->handler->processItem(
            $this->job([
                'set_values' => ['special_from_date' => '2026-12-01'],
                'adjust_price' => ['attribute' => 'special_price', 'based_on' => 'price', 'percent' => -10],
            ]),
            $this->item(2)
        );

        self::assertSame(ItemStatus::Skipped, $outcome->status);
        self::assertSame('Has no price to work from.', $outcome->message);
        self::assertSame([], $this->catalog->attributeWrites());
    }

    #[Test]
    public function itSkipsAProductThatNoLongerExists(): void
    {
        $outcome = $this->handler->processItem($this->job(['set_values' => ['status' => 'Disabled']]), $this->item(99));

        self::assertSame(ItemStatus::Skipped, $outcome->status);
    }

    #[Test]
    public function itChangesCategoriesAndKeepsTheOldOnes(): void
    {
        $outcome = $this->handler->processItem($this->job(['categories' => ['mode' => 'remove', 'category_ids' => [3]]]), $this->item(2));

        self::assertSame(
            [['field' => 'categories', 'old' => '3,7', 'new' => '7']],
            array_map(static fn (FieldChange $change): array => $change->toArray(), $outcome->changes)
        );
        self::assertSame([7], $this->catalog->categoryIds(2));
    }

    #[Test]
    public function itAddsTierPricesAndKeepsTheOldOnesInTheChange(): void
    {
        $this->catalog->writeTierPrices(1, [new TierPrice(5, 18.00, TierPrice::TYPE_FIXED)]);

        $outcome = $this->handler->processItem(
            $this->job(['tier_prices' => ['mode' => 'add', 'prices' => [['qty' => 10, 'percent_off' => 15], ['qty' => 5, 'price' => 17.50]]]]),
            $this->item(1)
        );

        self::assertSame(
            [['field' => 'tier_price', 'old' => '5+ at 18.00', 'new' => '5+ at 17.50; 10+ at 15% off']],
            array_map(static fn (FieldChange $change): array => $change->toArray(), $outcome->changes)
        );
        self::assertCount(2, $this->catalog->tierPrices(1));
    }

    #[Test]
    public function itRemovesAllTierPricesAndSkipsAProductWithoutAny(): void
    {
        $this->catalog->writeTierPrices(1, [new TierPrice(5, 18.00, TierPrice::TYPE_FIXED)]);

        $removed = $this->handler->processItem($this->job(['tier_prices' => ['mode' => 'remove_all']]), $this->item(1));
        $none = $this->handler->processItem($this->job(['tier_prices' => ['mode' => 'remove_all']]), $this->item(2));

        self::assertSame(ItemStatus::Applied, $removed->status);
        self::assertSame([], $this->catalog->tierPrices(1));
        self::assertSame(ItemStatus::Skipped, $none->status);
    }

    #[Test]
    public function itFailsTheItemWhenTheChangeIsNoLongerValid(): void
    {
        $outcome = $this->handler->processItem($this->job(['set_values' => ['color' => 'Purple']]), $this->item(1));

        self::assertSame(ItemStatus::Failed, $outcome->status);
        self::assertStringContainsString('"Purple" is not an option of color', $outcome->message);
    }

    #[Test]
    public function itNeedsTheProductAndMassUpdatePermissions(): void
    {
        self::assertSame(
            ['Magento_Catalog::products', 'Magento_Catalog::update_attributes'],
            $this->handler->getRequiredAclResources($this->job(['set_values' => ['status' => '2']]))
        );
    }

    /**
     * @param array<string, mixed> $change
     */
    #[Test]
    public function itRemovesStoreViewValuesThatHideTheNewDefaultWhenAsked(): void
    {
        $this->storeValues->withStoreValue(1, 'status', 'Dutch (nl)')->withStoreValue(2, 'status', 'Dutch (nl)');

        $changed = $this->handler->processItem($this->job(['set_values' => ['status' => '2'], 'clear_store_values' => true]), $this->item(1));
        $alreadyDefault = $this->handler->processItem($this->job(['set_values' => ['status' => '2'], 'clear_store_values' => true]), $this->item(2));

        self::assertSame(ItemStatus::Applied, $changed->status);
        self::assertSame('Removed its own Status in Dutch (nl), so the default shows there too.', $changed->message);
        self::assertSame(
            [['field' => 'status', 'old' => '1', 'new' => '2'], ['field' => 'status', 'old' => 'own value', 'new' => null, 'store_id' => 4]],
            array_map(static fn ($change): array => $change->toArray(), $changed->changes)
        );
        self::assertSame(ItemStatus::Applied, $alreadyDefault->status);
        self::assertSame([], $this->storeValues->remaining());
        self::assertSame(['status' => '2'], $this->catalog->attributeWrites()[1]['values'], 'The unchanged default is written again so Magento reindexes');
    }

    #[Test]
    public function itLeavesStoreViewValuesAloneByDefault(): void
    {
        $this->storeValues->withStoreValue(1, 'status', 'Dutch (nl)');

        $this->handler->processItem($this->job(['set_values' => ['status' => '2']]), $this->item(1));

        self::assertCount(1, $this->storeValues->remaining());
    }

    #[Test]
    public function aChangeInOneStoreViewNotesWhenTheOldValueWasInherited(): void
    {
        $this->storeValues->withStoreValue(2, 'special_price', 'Nederlands (nl)', 4, '9.00');

        $first = $this->handler->processItem($this->job(['set_values' => ['status' => '2'], 'store_id' => 4]), $this->item(1));
        $second = $this->handler->processItem($this->job(['set_values' => ['special_price' => '8.00'], 'store_id' => 4]), $this->item(2));

        self::assertTrue($first->changes[0]->isOldInherited);
        self::assertSame(4, $first->changes[0]->storeId);
        self::assertFalse($second->changes[0]->isOldInherited);
    }

    #[Test]
    public function aJobAnAutomationChoseBySalesNeedsTheSalesPermission(): void
    {
        $bySales = new Job(3, ProductUpdateJobHandler::TYPE, 7, null, 'Sync', [ProductUpdateJobHandler::USES_SALES_DATA => true], JobStatus::Paused, '');

        self::assertContains(UpdatePreparer::ACL_SALES, $this->handler->getRequiredAclResources($bySales));
        self::assertNotContains(UpdatePreparer::ACL_SALES, $this->handler->getRequiredAclResources($this->job(['set_values' => ['status' => '2']])));
    }

    #[Test]
    public function anUndoItemPutsBackStoreViewValuesEvenWithoutOtherValues(): void
    {
        $job = new Job(2, ProductUpdateJobHandler::TYPE, 7, null, 'Undo job #1', [ProductUpdateJobHandler::REVERT_OF => 1], JobStatus::Running, '');
        $this->storeValues->withStoreValue(1, 'status', 'Nederlands (nl)', 4, '2');
        $item = new JobItem(5, 2, 'product', '1', [StoreValueClearer::STORE_WRITES => [
            ['attribute' => 'meta_keyword', 'store_id' => 4, 'value' => 'tas'],
            ['attribute' => 'status', 'store_id' => 4, 'value' => null],
        ]], ItemStatus::Approved);

        $outcome = $this->handler->processItem($job, $item);

        self::assertSame(ItemStatus::Applied, $outcome->status, $outcome->message);
        self::assertContains(['product' => 1, 'values' => ['meta_keyword' => 'tas'], 'store' => 4], $this->catalog->attributeWrites());
        self::assertSame([], $this->storeValues->remaining());
    }

    #[Test]
    public function aJobThatUndoesAnotherPutsBackEachProductsOwnValuesInItsStoreView(): void
    {
        $job = new Job(2, ProductUpdateJobHandler::TYPE, 7, null, 'Undo job #1', [ProductUpdateJobHandler::REVERT_OF => 1], JobStatus::Running, '');
        $item = new JobItem(5, 2, 'product', '2', [
            ProductUpdateJobHandler::REVERT_VALUES => ['status' => '1', 'special_price' => null],
            ProductUpdateJobHandler::ITEM_CATEGORIES => ['mode' => 'replace', 'category_ids' => [3]],
            ProductUpdateJobHandler::ITEM_STORE_ID => 1,
        ], ItemStatus::Approved);

        $outcome = $this->handler->processItem($job, $item);

        self::assertSame(ItemStatus::Applied, $outcome->status, $outcome->message);
        self::assertSame([['product' => 2, 'values' => ['status' => '1'], 'store' => 1]], $this->catalog->attributeWrites());
        self::assertSame([3], $this->catalog->categoryIds(2));
    }

    #[Test]
    public function anUndoLeavesAProductThatWasChangedAgainWhileTheUndoWaited(): void
    {
        $job = new Job(2, ProductUpdateJobHandler::TYPE, 7, null, 'Undo job #1', [ProductUpdateJobHandler::REVERT_OF => 1], JobStatus::Running, '');
        $changedSince = new JobItem(5, 2, 'product', '1', [
            ProductUpdateJobHandler::REVERT_VALUES => ['price' => '10.00'],
            ProductUpdateJobHandler::REVERT_EXPECTED => [(new FieldChange('price', '10.00', '12.00'))->toArray()],
        ], ItemStatus::Approved);
        $asLeft = new JobItem(6, 2, 'product', '1', [
            ProductUpdateJobHandler::REVERT_VALUES => ['price' => '10.00'],
            ProductUpdateJobHandler::REVERT_EXPECTED => [(new FieldChange('price', '10.00', '19.95'))->toArray()],
        ], ItemStatus::Approved);

        $skipped = $this->handler->processItem($job, $changedSince);
        $nothingWritten = $this->catalog->attributeWrites();
        $applied = $this->handler->processItem($job, $asLeft);

        self::assertSame(ItemStatus::Skipped, $skipped->status);
        self::assertSame('Changed again after job #1, so nothing is put back. Change it by hand if needed.', $skipped->message);
        self::assertSame([], $nothingWritten);
        self::assertSame(ItemStatus::Applied, $applied->status, $applied->message);
    }

    private function job(array $change): Job
    {
        return new Job(1, ProductUpdateJobHandler::TYPE, 7, null, 'Test', ['change' => $change], JobStatus::Running, '');
    }

    private function item(int $productId): JobItem
    {
        return new JobItem($productId, 1, 'product', (string)$productId, [], ItemStatus::Running);
    }
}
