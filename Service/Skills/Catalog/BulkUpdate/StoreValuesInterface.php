<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * Values products have in a store view of their own, which hide a change of the default value there
 */
interface StoreValuesInterface
{
    /**
     * @param list<int> $productIds
     * @param list<string> $attributeCodes
     * @return list<array{store_view: string, attribute: string, products: int}> Per store view and attribute,
     *         how many of the products have their own value
     */
    public function overrides(array $productIds, array $attributeCodes): array;

    /**
     * Remove the product's own values, so the default applies there
     *
     * @param list<string> $attributeCodes
     * @param int|null $storeId Only in this store view; null for every store view
     * @return list<array{attribute: string, store_id: int, store_view: string, value: ?string}> What was removed
     */
    public function clear(int $productId, array $attributeCodes, ?int $storeId = null): array;

    /**
     * The product's own values in every store view, without removing them
     *
     * @param list<string> $attributeCodes
     * @return list<array{attribute: string, store_id: int, store_view: string, value: ?string}>
     */
    public function valuesOf(int $productId, array $attributeCodes): array;

    /**
     * @param list<string> $attributeCodes
     * @return list<string> The attributes the product has a value of its own for in this store view
     */
    public function ownValueCodes(int $productId, array $attributeCodes, int $storeId): array;
}
