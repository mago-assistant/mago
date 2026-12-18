<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductCatalogInterface;

/**
 * Products in memory with their attribute values and categories. Writes change the products and are
 * recorded, so a test can check both what was written and what the product holds afterwards.
 */
final class FakeProductCatalog implements ProductCatalogInterface
{
    /** @var array<int, array{sku: string, name: string, values: array<string, ?string>, categories: list<int>}> */
    private array $products = [];

    /** @var list<array{product: int, values: array<string, ?string>, store: int}> */
    private array $attributeWrites = [];

    /** @var array<int, list<\MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\TierPrice>> */
    private array $tierPrices = [];

    /** @var array<int, int> product id => parent product id */
    private array $parents = [];

    /**
     * @param array<string, ?string> $values
     * @param list<int> $categories
     */
    public function withProduct(int $productId, string $sku, array $values = [], array $categories = []): self
    {
        $this->products[$productId] = ['sku' => $sku, 'name' => 'Product ' . $sku, 'values' => $values, 'categories' => $categories];

        return $this;
    }

    public function exists(int $productId): bool
    {
        return isset($this->products[$productId]);
    }

    public function withParent(int $productId, int $parentId): self
    {
        $this->parents[$productId] = $parentId;

        return $this;
    }

    public function parentIds(array $productIds): array
    {
        return array_intersect_key($this->parents, array_flip($productIds));
    }

    public function attributeValues(int $productId, array $attributeCodes, int $storeId): array
    {
        return array_combine(
            $attributeCodes,
            array_map(fn (string $code): ?string => $this->products[$productId]['values'][$code] ?? null, $attributeCodes)
        );
    }

    public function categoryIds(int $productId): array
    {
        return $this->products[$productId]['categories'];
    }

    /** @var list<int> Every product id whose label was looked up */
    private array $labelLookups = [];

    /**
     * @return list<int>
     */
    public function labelLookups(): array
    {
        return $this->labelLookups;
    }

    public function labels(array $productIds): array
    {
        $this->labelLookups = array_merge($this->labelLookups, array_values($productIds));
        $labels = [];
        foreach ($productIds as $productId) {
            if (isset($this->products[$productId])) {
                $labels[$productId] = ['sku' => $this->products[$productId]['sku'], 'name' => $this->products[$productId]['name']];
            }
        }

        return $labels;
    }

    public function writeAttributes(int $productId, array $values, int $storeId): void
    {
        $this->attributeWrites[] = ['product' => $productId, 'values' => $values, 'store' => $storeId];
        $this->products[$productId]['values'] = array_replace($this->products[$productId]['values'], $values);
    }

    public function tierPrices(int $productId): array
    {
        return $this->tierPrices[$productId] ?? [];
    }

    public function writeTierPrices(int $productId, array $prices): void
    {
        $this->tierPrices[$productId] = $prices;
    }

    public function writeCategories(int $productId, array $categoryIds): void
    {
        $this->products[$productId]['categories'] = $categoryIds;
    }

    public function value(int $productId, string $code): ?string
    {
        return $this->products[$productId]['values'][$code] ?? null;
    }

    /**
     * @return list<array{product: int, values: array<string, ?string>, store: int}>
     */
    public function attributeWrites(): array
    {
        return $this->attributeWrites;
    }
}
