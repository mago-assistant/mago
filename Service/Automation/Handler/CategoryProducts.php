<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

use Magento\Framework\App\ResourceConnection;

class CategoryProducts implements CategoryProductsInterface
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function exists(int $categoryId): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return (bool)$connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('catalog_category_entity'), ['entity_id'])
                ->where('entity_id = ?', $categoryId)
        );
    }

    public function productIds(int $categoryId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $ids = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('catalog_category_product'), ['product_id'])
                ->where('category_id = ?', $categoryId)
                ->order('product_id ASC')
        ));

        return array_values($ids);
    }
}
