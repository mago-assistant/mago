<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\StoreValuesInterface;

final class FakeStoreValues implements StoreValuesInterface
{
    /** @var list<array{product: int, attribute: string, store_id: int, store_view: string, value: ?string}> */
    private array $values = [];

    public function withStoreValue(int $productId, string $attribute, string $storeView, int $storeId = 4, ?string $value = 'own value'): self
    {
        $this->values[] = ['product' => $productId, 'attribute' => $attribute, 'store_id' => $storeId, 'store_view' => $storeView, 'value' => $value];

        return $this;
    }

    public function overrides(array $productIds, array $attributeCodes): array
    {
        $counts = [];
        foreach ($this->values as $value) {
            if (in_array($value['product'], $productIds, true) && in_array($value['attribute'], $attributeCodes, true)) {
                $key = $value['store_view'] . '|' . $value['attribute'];
                $counts[$key] = ['store_view' => $value['store_view'], 'attribute' => $value['attribute'], 'products' => ($counts[$key]['products'] ?? 0) + 1];
            }
        }

        return array_values($counts);
    }

    public function clear(int $productId, array $attributeCodes, ?int $storeId = null): array
    {
        $cleared = array_filter($this->values, fn (array $value): bool => $this->matches($value, $productId, $attributeCodes, $storeId));
        $this->values = array_values(array_diff_key($this->values, $cleared));

        return array_values(array_map(
            static fn (array $value): array => [
                'attribute' => $value['attribute'],
                'store_id' => $value['store_id'],
                'store_view' => $value['store_view'],
                'value' => $value['value'],
            ],
            $cleared
        ));
    }

    public function valuesOf(int $productId, array $attributeCodes): array
    {
        return array_values(array_map(
            static fn (array $value): array => ['attribute' => $value['attribute'], 'store_id' => $value['store_id'], 'store_view' => $value['store_view'], 'value' => $value['value']],
            array_filter($this->values, fn (array $value): bool => $this->matches($value, $productId, $attributeCodes, null))
        ));
    }

    public function ownValueCodes(int $productId, array $attributeCodes, int $storeId): array
    {
        return array_values(array_unique(array_column(
            array_filter($this->values, fn (array $value): bool => $this->matches($value, $productId, $attributeCodes, $storeId)),
            'attribute'
        )));
    }

    /**
     * @return list<array{product: int, attribute: string, store_id: int, store_view: string, value: ?string}>
     */
    public function remaining(): array
    {
        return $this->values;
    }

    /**
     * @param array{product: int, attribute: string, store_id: int} $value
     * @param list<string> $attributeCodes
     */
    private function matches(array $value, int $productId, array $attributeCodes, ?int $storeId): bool
    {
        return $value['product'] === $productId
            && in_array($value['attribute'], $attributeCodes, true)
            && ($storeId === null || $value['store_id'] === $storeId);
    }
}
