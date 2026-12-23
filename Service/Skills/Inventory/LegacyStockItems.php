<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Inventory;

use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockItemCriteriaInterfaceFactory;
use Magento\CatalogInventory\Api\StockItemRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;

/**
 * Catalog stock items of several products in one query, for stock_level
 */
class LegacyStockItems
{
    public function __construct(
        private readonly StockItemRepositoryInterface $stockItemRepository,
        private readonly StockItemCriteriaInterfaceFactory $stockItemCriteriaFactory,
        private readonly StockRegistryInterface $stockRegistry
    ) {
    }

    /**
     * @param list<int> $productIds
     * @return array<int, StockItemInterface> Keyed by product id. A product without a stock item gets
     *     the empty one Magento's stock registry answers with.
     */
    public function forProducts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $criteria = $this->stockItemCriteriaFactory->create();
        $criteria->setProductsFilter($productIds);

        $items = [];
        foreach ($this->stockItemRepository->getList($criteria)->getItems() as $item) {
            $items[(int)$item->getProductId()] ??= $item;
        }
        foreach ($productIds as $productId) {
            $items[$productId] ??= $this->stockRegistry->getStockItem($productId);
        }

        return $items;
    }
}
