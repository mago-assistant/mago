<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * Reads and writes the product data a bulk update touches, one product at a time
 */
interface ProductCatalogInterface
{
    public function exists(int $productId): bool;

    /**
     * The configurable product each size or colour belongs to
     *
     * @param list<int> $productIds
     * @return array<int, int> product id => parent product id, only for products that have one
     */
    public function parentIds(array $productIds): array;

    /**
     * The values the product has in the store scope, falling back to the default scope as the
     * storefront does. A value the product does not have is null.
     *
     * @param list<string> $attributeCodes
     * @return array<string, ?string>
     */
    public function attributeValues(int $productId, array $attributeCodes, int $storeId): array;

    /**
     * @return list<int>
     */
    public function categoryIds(int $productId): array;

    /**
     * @param list<int> $productIds
     * @return array<int, array{sku: string, name: string}>
     */
    public function labels(array $productIds): array;

    /**
     * @param array<string, ?string> $values
     */
    public function writeAttributes(int $productId, array $values, int $storeId): void;

    /**
     * @return list<TierPrice>
     */
    public function tierPrices(int $productId): array;

    /**
     * Make these the product's only price breaks
     *
     * @param list<TierPrice> $prices
     */
    public function writeTierPrices(int $productId, array $prices): void;

    /**
     * @param list<int> $categoryIds
     */
    public function writeCategories(int $productId, array $categoryIds): void;
}
