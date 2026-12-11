<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Inventory;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\DataObject;

/**
 * Products by SKU in one query, for the stock tools
 */
class InventoryProducts
{
    private const ADMIN_STORE_ID = 0;

    public function __construct(
        private readonly CollectionFactory $productCollectionFactory
    ) {
    }

    /**
     * @param list<string> $skus
     * @return array<string, InventoryProduct> Keyed by StockSkus::key() of the SKU
     */
    public function findBySkus(array $skus): array
    {
        if ($skus === []) {
            return [];
        }

        $collection = $this->productCollectionFactory->create()
            ->setStoreId(self::ADMIN_STORE_ID)
            ->addAttributeToSelect('name')
            ->addFieldToFilter('sku', ['in' => $skus]);

        $products = [];
        /** @var DataObject $product */
        foreach ($collection->getItems() as $product) {
            $sku = (string)$product->getData('sku');
            $products[StockSkus::key($sku)] = new InventoryProduct(
                (int)$product->getData('entity_id'),
                $sku,
                (string)$product->getData('name'),
                (string)$product->getData('type_id')
            );
        }

        return $products;
    }
}
