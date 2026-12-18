<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Catalog;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Registry;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\CategoryNamesInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductCatalog;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductSelection;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductSelectorInterface;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Category paths and the configurable product a size or colour belongs to, read through the
 * catalog's link field (entity_id here; row_id on Adobe Commerce with staging)
 */
final class CatalogNamesTest extends TestCase
{
    private const PARENT_CATEGORY = 'Mago Integration Parent';
    private const CHILD_CATEGORY = 'Mago Integration Child';

    /** @var list<int> */
    private array $categoryIds = [];

    protected function tearDown(): void
    {
        $objectManager = MagentoObjectManager::get();
        $registry = $objectManager->get(Registry::class);
        $registry->register('isSecureArea', true, true);
        foreach (array_reverse($this->categoryIds) as $categoryId) {
            $objectManager->get(CategoryRepositoryInterface::class)->deleteByIdentifier($categoryId);
        }
        $registry->unregister('isSecureArea');
    }

    #[Test]
    public function itNamesACategoryByItsPathWithoutTheRoots(): void
    {
        $parent = $this->createCategory(self::PARENT_CATEGORY, 2);
        $child = $this->createCategory(self::CHILD_CATEGORY, $parent);

        $names = MagentoObjectManager::get()->create(CategoryNamesInterface::class)->names([$child, $parent, 999999]);

        self::assertSame(
            [$parent => self::PARENT_CATEGORY, $child => self::PARENT_CATEGORY . ' > ' . self::CHILD_CATEGORY],
            [$parent => $names[$parent] ?? null, $child => $names[$child] ?? null]
        );
        self::assertArrayNotHasKey(999999, $names);
    }

    #[Test]
    public function itFindsTheConfigurableProductOfASizeOrColour(): void
    {
        $resource = MagentoObjectManager::get()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $link = $connection->fetchRow(
            $connection->select()
                ->from(['l' => $resource->getTableName('catalog_product_super_link')], ['product_id'])
                ->join(['p' => $resource->getTableName('catalog_product_entity')], 'p.entity_id = l.parent_id', ['parent_id' => 'p.entity_id'])
                ->limit(1)
        );
        if (!is_array($link)) {
            self::markTestSkipped('The shop has no configurable products.');
        }

        $parents = MagentoObjectManager::get()->create(ProductCatalog::class)->parentIds([(int)$link['product_id']]);

        self::assertSame([(int)$link['product_id'] => (int)$link['parent_id']], $parents);
    }

    #[Test]
    public function itReadsTheSkuAndNameOfManyProductsInOneGo(): void
    {
        $resource = MagentoObjectManager::get()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $skus = $connection->fetchPairs(
            $connection->select()->from($resource->getTableName('catalog_product_entity'), ['entity_id', 'sku'])->order('entity_id ASC')->limit(3)
        );

        $labels = MagentoObjectManager::get()->create(ProductCatalog::class)->labels(array_map('intval', array_keys($skus)));

        self::assertSame(array_map('intval', array_keys($skus)), array_keys($labels));
        self::assertSame(array_values($skus), array_column($labels, 'sku'));
        self::assertNotSame('', $labels[array_key_first($labels)]['name']);
    }

    #[Test]
    public function aLimitedSelectionAlwaysHoldsTheFirstProductsById(): void
    {
        $selector = MagentoObjectManager::get()->create(ProductSelectorInterface::class);
        $selection = ProductSelection::fromParams(['category_ids' => [4]]);

        $first = $selector->select($selection, 0, 3);
        $all = $selector->select($selection, 0, 1000);

        self::assertSame(array_slice($all, 0, 3), $first);
    }

    private function createCategory(string $name, int $parentId): int
    {
        $objectManager = MagentoObjectManager::get();
        $category = $objectManager->get(CategoryInterfaceFactory::class)->create();
        $category->setName($name)->setParentId($parentId)->setIsActive(true)->setIncludeInMenu(false);
        $categoryId = (int)$objectManager->get(CategoryRepositoryInterface::class)->save($category)->getId();
        $this->categoryIds[] = $categoryId;

        return $categoryId;
    }
}
