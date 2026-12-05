<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Skills\Analytics\ProductData;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData\AttributeFillRateReport;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData\AttributeFillRateScope;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Issue #319: the attribute fill rate report reads the real EAV tables. Read only: nothing is written.
 */
final class AttributeFillRateReportTest extends TestCase
{
    #[Test]
    public function everyProductHasANameOnTheDefaultScope(): void
    {
        $report = $this->report()->build(new AttributeFillRateScope(isIncludingSystem: true));
        if ($report['product_count'] === 0) {
            self::markTestSkipped('Needs a catalog with products');
        }

        $name = $this->row($report['attributes'], 'name');

        self::assertSame($report['product_count'], $name['applicable_count']);
        self::assertSame($name['applicable_count'], $name['filled_count']);
    }

    #[Test]
    public function theFilledCountMatchesAnIndependentCountOfTheValueTable(): void
    {
        $report = $this->report()->build(new AttributeFillRateScope(isIncludingSystem: true));
        if ($report['product_count'] === 0) {
            self::markTestSkipped('Needs a catalog with products');
        }
        $description = $this->row($report['attributes'], 'description');

        self::assertSame($this->filledDescriptions(), $description['filled_count']);
    }

    #[Test]
    public function aStoreViewCountsNoMoreProductsThanTheWholeCatalog(): void
    {
        $store = MagentoObjectManager::get()->get(StoreManagerInterface::class)->getDefaultStoreView();
        if ($store === null) {
            self::markTestSkipped('Needs a store view');
        }
        $report = $this->report();
        $catalog = $report->build(new AttributeFillRateScope());

        $storeView = $report->build(new AttributeFillRateScope((int)$store->getId(), (int)$store->getWebsiteId()));

        self::assertLessThanOrEqual($catalog['product_count'], $storeView['product_count']);
        foreach ($storeView['attributes'] as $row) {
            self::assertLessThanOrEqual($row['applicable_count'], $row['filled_count'], $row['attribute_code']);
        }
    }

    /**
     * A store view value over an empty default counts as filled in that store view only. Written in a
     * transaction that is rolled back, so the catalog is left as it was (PR #366 review).
     */
    #[Test]
    public function aStoreViewValueOverAnEmptyDefaultCountsInThatStoreViewOnly(): void
    {
        [$productLink, $store] = $this->productWithoutDefault('meta_title');

        [$defaultBefore, $storeBefore, $defaultAfter, $storeAfter] = $this->countsAroundStoreValue(
            'meta_title',
            $productLink,
            $store,
            'Store view title'
        );

        self::assertSame($storeBefore + 1, $storeAfter);
        self::assertSame($defaultBefore, $defaultAfter);
    }

    /**
     * A blank store view value replaces a filled default: the product is empty in that store view.
     */
    #[Test]
    public function aBlankStoreViewValueOverridesAFilledDefault(): void
    {
        [$productLink, $store] = $this->productWithDefault('name');

        [$defaultBefore, $storeBefore, $defaultAfter, $storeAfter] = $this->countsAroundStoreValue(
            'name',
            $productLink,
            $store,
            ''
        );

        self::assertSame($storeBefore - 1, $storeAfter);
        self::assertSame($defaultBefore, $defaultAfter);
    }

    /**
     * Filled counts on the default scope and in the store view, before and after writing one store value.
     *
     * @return array{int,int,int,int}
     */
    private function countsAroundStoreValue(string $code, int $productLink, StoreInterface $store, string $value): array
    {
        $storeScope = new AttributeFillRateScope((int)$store->getId(), (int)$store->getWebsiteId(), isIncludingSystem: true);
        $defaultScope = new AttributeFillRateScope(isIncludingSystem: true);
        $filled = fn (AttributeFillRateScope $scope): int => $this->row($this->freshReport()->build($scope)['attributes'], $code)['filled_count'];
        $connection = MagentoObjectManager::get()->get(ResourceConnection::class)->getConnection();

        $before = [$filled($defaultScope), $filled($storeScope)];
        $connection->beginTransaction();
        try {
            $connection->insertOnDuplicate($this->valueTable($code), [
                $this->linkField() => $productLink,
                'attribute_id' => $this->attributeId($code),
                'store_id' => (int)$store->getId(),
                'value' => $value,
            ], ['value']);

            return [...$before, $filled($defaultScope), $filled($storeScope)];
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return array{int,StoreInterface} Link field value of a product in the default store view's website
     */
    private function productWithoutDefault(string $code): array
    {
        return $this->productInDefaultWebsite($code, 'v.value IS NULL');
    }

    /**
     * @return array{int,StoreInterface}
     */
    private function productWithDefault(string $code): array
    {
        return $this->productInDefaultWebsite($code, "TRIM(v.value) <> ''");
    }

    /**
     * @return array{int,StoreInterface}
     */
    private function productInDefaultWebsite(string $code, string $valueCondition): array
    {
        $store = MagentoObjectManager::get()->get(StoreManagerInterface::class)->getDefaultStoreView();
        if ($store === null) {
            self::markTestSkipped('Needs a store view');
        }
        $resource = MagentoObjectManager::get()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $link = $this->linkField();
        $select = $connection->select()
            ->from(['p' => $resource->getTableName('catalog_product_entity')], ['p.' . $link])
            ->join(
                ['w' => $resource->getTableName('catalog_product_website')],
                $connection->quoteInto('w.product_id = p.entity_id AND w.website_id = ?', (int)$store->getWebsiteId()),
                []
            )
            ->join(
                ['s' => $resource->getTableName('eav_entity_attribute')],
                $connection->quoteInto('s.attribute_set_id = p.attribute_set_id AND s.attribute_id = ?', $this->attributeId($code)),
                []
            )
            ->joinLeft(
                ['v' => $this->valueTable($code)],
                sprintf('v.%1$s = p.%1$s AND v.store_id = 0 AND ', $link)
                    . $connection->quoteInto('v.attribute_id = ?', $this->attributeId($code)),
                []
            )
            ->joinLeft(
                ['o' => $this->valueTable($code)],
                sprintf('o.%1$s = p.%1$s AND o.store_id = %2$d AND ', $link, (int)$store->getId())
                    . $connection->quoteInto('o.attribute_id = ?', $this->attributeId($code)),
                []
            )
            ->where($valueCondition)
            ->where('o.value_id IS NULL')
            ->limit(1);
        $productLink = (int)$connection->fetchOne($select);
        if ($productLink === 0) {
            self::markTestSkipped('Needs a product in the website of ' . $store->getCode() . ' for ' . $code);
        }

        return [$productLink, $store];
    }

    private function attributeId(string $code): int
    {
        return (int)MagentoObjectManager::get()->get(EavConfig::class)->getAttribute('catalog_product', $code)->getAttributeId();
    }

    private function valueTable(string $code): string
    {
        return (string)MagentoObjectManager::get()->get(EavConfig::class)->getAttribute('catalog_product', $code)->getBackendTable();
    }

    private function linkField(): string
    {
        return MagentoObjectManager::get()->get(MetadataPool::class)->getMetadata(ProductInterface::class)->getLinkField();
    }

    private function freshReport(): AttributeFillRateReport
    {
        return MagentoObjectManager::get()->create(AttributeFillRateReport::class);
    }

    private function report(): AttributeFillRateReport
    {
        return MagentoObjectManager::get()->get(AttributeFillRateReport::class);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function row(array $rows, string $code): array
    {
        $matching = array_values(array_filter($rows, static fn (array $row): bool => $row['attribute_code'] === $code));
        self::assertCount(1, $matching, $code . ' is reported once');

        return $matching[0];
    }

    private function filledDescriptions(): int
    {
        $resource = MagentoObjectManager::get()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $linkField = MagentoObjectManager::get()->get(MetadataPool::class)->getMetadata(ProductInterface::class)->getLinkField();
        $select = $connection->select()
            ->from(['v' => $resource->getTableName('catalog_product_entity_text')], [new \Zend_Db_Expr('COUNT(DISTINCT p.entity_id)')])
            ->join(['p' => $resource->getTableName('catalog_product_entity')], sprintf('p.%1$s = v.%1$s', $linkField), [])
            ->join(['a' => $resource->getTableName('eav_attribute')], 'a.attribute_id = v.attribute_id', [])
            ->join(['t' => $resource->getTableName('eav_entity_type')], 't.entity_type_id = a.entity_type_id', [])
            ->join(
                ['s' => $resource->getTableName('eav_entity_attribute')],
                's.attribute_set_id = p.attribute_set_id AND s.attribute_id = a.attribute_id',
                []
            )
            ->where('t.entity_type_code = ?', 'catalog_product')
            ->where('a.attribute_code = ?', 'description')
            ->where('v.store_id = 0')
            ->where("TRIM(v.value) <> ''");

        return (int)$connection->fetchOne($select);
    }
}
