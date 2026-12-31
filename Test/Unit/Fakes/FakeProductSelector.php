<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductSelection;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductSelectorInterface;

/**
 * Every selection matches the same products, until a test changes them. A selection by SKU matches
 * the products of those SKUs instead, ignoring case as MySQL does, when the test says which SKU is
 * which product and has not set the matches itself.
 */
final class FakeProductSelector implements ProductSelectorInterface
{
    /**
     * @param list<int> $productIds
     * @param array<string, int> $idsBySku
     */
    public function __construct(
        private array $productIds,
        private array $idsBySku = []
    ) {
        $this->idsBySku = array_change_key_case($idsBySku, CASE_LOWER);
    }

    /**
     * @param list<int> $productIds
     */
    public function givenMatches(array $productIds): void
    {
        $this->productIds = $productIds;
        $this->idsBySku = [];
    }

    public function select(ProductSelection $selection, int $storeId, int $limit): array
    {
        return array_slice($this->matching($selection), 0, $limit);
    }

    public function count(ProductSelection $selection, int $storeId): int
    {
        return count($this->matching($selection));
    }

    /**
     * @return list<int>
     */
    private function matching(ProductSelection $selection): array
    {
        if ($this->idsBySku === [] || $selection->skus === []) {
            return $this->productIds;
        }

        $ids = array_values(array_filter(array_map(fn (string $sku): ?int => $this->idsBySku[mb_strtolower($sku)] ?? null, $selection->skus)));
        sort($ids);

        return $ids;
    }
}
