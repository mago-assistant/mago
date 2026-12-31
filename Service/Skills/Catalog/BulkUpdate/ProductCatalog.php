<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\TierPriceInterface;
use Magento\Catalog\Api\Data\TierPriceInterfaceFactory;
use Magento\Catalog\Api\TierPriceStorageInterface;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Catalog\CatalogEntityLink;

/**
 * Writes go through the same service as the admin's "Update attributes" mass action, which keeps the
 * indexes and URL rewrites in step, and through the category link service for categories.
 */
class ProductCatalog implements ProductCatalogInterface
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ProductResource $productResource,
        private readonly ProductAction $productAction,
        private readonly CategoryLinkWriter $categoryLinkWriter,
        private readonly TierPriceStorageInterface $tierPriceStorage,
        private readonly TierPriceInterfaceFactory $tierPriceFactory,
        private readonly CatalogEntityLink $entityLink
    ) {
    }

    public function exists(int $productId): bool
    {
        return $this->labels([$productId]) !== [];
    }

    public function parentIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(['link' => $this->resourceConnection->getTableName('catalog_product_super_link')], ['product_id'])
            ->join(
                ['parent' => $this->resourceConnection->getTableName('catalog_product_entity')],
                sprintf('parent.%s = link.parent_id', $this->entityLink->field(ProductInterface::class)),
                ['parent_id' => 'parent.entity_id']
            )
            ->where('link.product_id IN (?)', $productIds);
        $this->entityLink->onlyCurrentVersion($select, 'parent', ProductInterface::class);

        return array_map('intval', $connection->fetchPairs($select));
    }

    public function attributeValues(int $productId, array $attributeCodes, int $storeId): array
    {
        $values = array_map(
            fn (string $code): ?string => $this->rawValue($productId, $code, $storeId),
            $attributeCodes
        );

        return array_combine($attributeCodes, $values);
    }

    public function categoryIds(int $productId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $ids = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('catalog_category_product'), ['category_id'])
                ->where('product_id = ?', $productId)
        ));
        sort($ids);

        return $ids;
    }

    public function labels(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $linkField = $this->entityLink->field(ProductInterface::class);
        $select = $connection->select()
            ->from(['product' => $this->resourceConnection->getTableName('catalog_product_entity')], ['entity_id', 'sku'])
            ->joinLeft(
                ['name' => $this->resourceConnection->getTableName('catalog_product_entity_varchar')],
                sprintf('name.%1$s = product.%1$s AND name.store_id = 0', $linkField)
                    . $connection->quoteInto(' AND name.attribute_id = ?', (int)($this->productResource->getAttribute('name') ?: null)?->getId()),
                ['name' => 'name.value']
            )
            ->where('product.entity_id IN (?)', $productIds);
        $this->entityLink->onlyCurrentVersion($select, 'product', ProductInterface::class);
        $rows = $connection->fetchAll($select);

        return array_replace(...array_map(
            static fn (array $row): array => [(int)$row['entity_id'] => ['sku' => (string)$row['sku'], 'name' => (string)($row['name'] ?? '')]],
            $rows === [] ? [[]] : $rows
        ));
    }

    public function writeAttributes(int $productId, array $values, int $storeId): void
    {
        $this->productAction->updateAttributes([$productId], $values, $storeId);
    }

    public function writeCategories(int $productId, array $categoryIds): void
    {
        if (!isset($this->labels([$productId])[$productId])) {
            throw BulkUpdateException::because(sprintf('Product %d no longer exists.', $productId));
        }

        $this->categoryLinkWriter->write($productId, array_values(array_map('intval', $categoryIds)));
    }

    public function tierPrices(int $productId): array
    {
        $sku = $this->sku($productId);

        return $sku === null ? [] : array_values(array_map(
            static fn (TierPriceInterface $price): TierPrice => new TierPrice(
                (float)$price->getQuantity(),
                (float)$price->getPrice(),
                $price->getPriceType() === TierPriceInterface::PRICE_TYPE_DISCOUNT ? TierPrice::TYPE_DISCOUNT : TierPrice::TYPE_FIXED,
                (string)$price->getCustomerGroup(),
                (int)$price->getWebsiteId()
            ),
            $this->tierPriceStorage->get([$sku])
        ));
    }

    /**
     * Replace with the new list; an empty list removes the ones there are, which replace() cannot
     */
    public function writeTierPrices(int $productId, array $prices): void
    {
        $sku = $this->sku($productId) ?? throw BulkUpdateException::because(sprintf('Product %d no longer exists.', $productId));
        $toMagento = fn (TierPrice $price): TierPriceInterface => $this->toMagento($sku, $price);
        $result = $prices === []
            ? $this->tierPriceStorage->delete(array_map($toMagento, $this->tierPrices($productId)))
            : $this->tierPriceStorage->replace(array_map($toMagento, $prices));

        if ($result !== []) {
            throw BulkUpdateException::because(sprintf(
                'Magento refused the tier prices: %s',
                implode(' ', array_unique(array_map(
                    static fn ($failure): string => (string)__($failure->getMessage(), $failure->getParameters()),
                    $result
                )))
            ));
        }
    }

    private function toMagento(string $sku, TierPrice $price): TierPriceInterface
    {
        $tierPrice = $this->tierPriceFactory->create();
        $tierPrice->setSku($sku);
        $tierPrice->setQuantity($price->quantity);
        $tierPrice->setPrice($price->value);
        $tierPrice->setPriceType($price->type === TierPrice::TYPE_DISCOUNT ? TierPriceInterface::PRICE_TYPE_DISCOUNT : TierPriceInterface::PRICE_TYPE_FIXED);
        $tierPrice->setCustomerGroup($price->customerGroup);
        $tierPrice->setWebsiteId($price->websiteId);

        return $tierPrice;
    }

    private function sku(int $productId): ?string
    {
        return $this->labels([$productId])[$productId]['sku'] ?? null;
    }

    /**
     * getAttributeRawValue() answers one code with the value itself, and false when there is none
     */
    private function rawValue(int $productId, string $code, int $storeId): ?string
    {
        $value = $this->productResource->getAttributeRawValue($productId, $code, $storeId);

        return is_scalar($value) && $value !== false ? (string)$value : null;
    }
}
