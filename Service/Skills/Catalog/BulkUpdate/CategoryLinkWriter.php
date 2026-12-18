<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\Indexer\Product\Category as ProductCategoryIndexer;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\IndexerRegistry;

/**
 * Puts a product in exactly these categories. Each category is loaded fresh: Magento's category
 * repository keeps one category object per process with the product list it first read, and in a
 * long-running queue consumer a later save compared against that stale list and silently wrote
 * nothing. What is in the database afterwards is checked, so a write that did not land fails.
 */
class CategoryLinkWriter
{
    private const LINK_TABLE = 'catalog_category_product';
    private const NEW_POSITION = 0;
    /** What the category resource saves as the category's products: product id => position */
    private const POSTED_PRODUCTS = 'posted_products';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly CategoryFactory $categoryFactory,
        private readonly CategoryResource $categoryResource,
        private readonly IndexerRegistry $indexerRegistry
    ) {
    }

    /**
     * @param list<int> $categoryIds
     * @throws BulkUpdateException When the categories in the database differ afterwards
     */
    public function write(int $productId, array $categoryIds): void
    {
        $current = $this->categoriesOf($productId);
        array_map(fn (int $categoryId) => $this->unlink($categoryId, $productId), array_values(array_diff($current, $categoryIds)));
        array_map(fn (int $categoryId) => $this->link($categoryId, $productId), array_values(array_diff($categoryIds, $current)));
        $this->reindex($productId);

        $missing = array_diff($categoryIds, $this->categoriesOf($productId));
        $left = array_diff($this->categoriesOf($productId), $categoryIds);
        if ($missing !== [] || $left !== []) {
            throw BulkUpdateException::because(sprintf(
                'The categories of product %d were not saved as asked (still missing: %s; still there: %s).',
                $productId,
                $missing === [] ? 'none' : implode(', ', $missing),
                $left === [] ? 'none' : implode(', ', $left)
            ));
        }
    }

    private function link(int $categoryId, int $productId): void
    {
        $category = $this->freshCategory($categoryId);
        $category->setData(self::POSTED_PRODUCTS, [$productId => self::NEW_POSITION] + $category->getProductsPosition());
        $this->categoryResource->save($category);
    }

    private function unlink(int $categoryId, int $productId): void
    {
        $category = $this->freshCategory($categoryId);
        $category->setData(self::POSTED_PRODUCTS, array_diff_key($category->getProductsPosition(), [$productId => true]));
        $this->categoryResource->save($category);
    }

    private function freshCategory(int $categoryId): \Magento\Catalog\Model\Category
    {
        $category = $this->categoryFactory->create();
        $this->categoryResource->load($category, $categoryId);
        if ($category->getId() === null) {
            throw BulkUpdateException::because(sprintf('Category %d no longer exists.', $categoryId));
        }

        return $category;
    }

    /**
     * @return list<int>
     */
    private function categoriesOf(int $productId): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_values(array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::LINK_TABLE), ['category_id'])
                ->where('product_id = ?', $productId)
        )));
    }

    private function reindex(int $productId): void
    {
        $indexer = $this->indexerRegistry->get(ProductCategoryIndexer::INDEXER_ID);
        if (!$indexer->isScheduled()) {
            $indexer->reindexRow($productId);
        }
    }
}
