<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Catalog;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\CategoryLinkWriter;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Category links written several times in one process, as the long-running queue consumer does
 */
final class CategoryLinkWriterTest extends TestCase
{
    private ResourceConnection $resourceConnection;
    private int $categoryId = 0;
    private int $productId = 0;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->resourceConnection = $objectManager->get(ResourceConnection::class);
        $category = $objectManager->get(CategoryFactory::class)->create();
        $category->setData(['name' => 'Mago link writer test', 'parent_id' => Category::TREE_ROOT_ID, 'is_active' => 0, 'path' => (string)Category::TREE_ROOT_ID]);
        $objectManager->get(CategoryResource::class)->save($category);
        $this->categoryId = (int)$category->getId();
        $connection = $this->resourceConnection->getConnection();
        $this->productId = (int)$connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName('catalog_product_entity'), ['MIN(entity_id)'])
        );
    }

    protected function tearDown(): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName('catalog_category_entity'),
            ['entity_id = ?' => $this->categoryId]
        );
    }

    #[Test]
    public function aProductAddedRemovedAndAddedAgainInOneProcessEndsUpInTheCategory(): void
    {
        $writer = MagentoObjectManager::get()->create(CategoryLinkWriter::class);
        MagentoObjectManager::get()->get(CategoryRepositoryInterface::class)->get($this->categoryId);
        $others = array_values(array_diff($this->categoriesOfProduct(), [$this->categoryId]));

        $writer->write($this->productId, array_merge($others, [$this->categoryId]));
        $writer->write($this->productId, $others);
        $writer->write($this->productId, array_merge($others, [$this->categoryId]));

        self::assertContains($this->categoryId, $this->categoriesOfProduct());
        $writer->write($this->productId, $others);
        self::assertNotContains($this->categoryId, $this->categoriesOfProduct());
    }

    /**
     * @return list<int>
     */
    private function categoriesOfProduct(): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('catalog_category_product'), ['category_id'])
                ->where('product_id = ?', $this->productId)
        ));
    }
}
