<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * Which products a bulk update covers. Every criterion narrows the selection; a selection without
 * any criterion is refused, so "all products" is never what an empty request means.
 */
final class ProductSelection
{
    public const STOCK_IN = 'in_stock';
    public const STOCK_OUT = 'out_of_stock';

    private const MAX_SKUS = 1000;

    /**
     * @param list<string> $skus
     * @param list<int> $categoryIds
     * @param list<AttributeFilter> $attributeFilters
     */
    private function __construct(
        public readonly array $skus,
        public readonly array $categoryIds,
        public readonly array $attributeFilters,
        public readonly ?string $stockStatus,
        public readonly ?float $maxQty,
        public readonly ?TopSellers $topSellers
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @throws BulkUpdateException
     */
    public static function fromParams(array $params): self
    {
        $selection = new self(
            self::skus($params['skus'] ?? []),
            array_values(array_unique(array_map('intval', (array)($params['category_ids'] ?? [])))),
            array_values(array_map(
                static fn (mixed $filter): AttributeFilter => AttributeFilter::fromArray(is_array($filter) ? $filter : []),
                (array)($params['attribute_filters'] ?? [])
            )),
            self::stockStatus($params['stock_status'] ?? null),
            isset($params['max_qty']) && is_numeric($params['max_qty']) ? (float)$params['max_qty'] : null,
            is_array($params['top_sellers'] ?? null) ? TopSellers::fromArray($params['top_sellers']) : null
        );

        if ($selection->hasNoCriteria()) {
            throw BulkUpdateException::because(
                'Say which products to change: SKUs, categories, attribute filters, stock or top sellers. '
                . 'A bulk update never covers the whole catalog by default.'
            );
        }

        return $selection;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'skus' => $this->skus,
            'category_ids' => $this->categoryIds,
            'attribute_filters' => array_map(static fn (AttributeFilter $filter): array => $filter->toArray(), $this->attributeFilters),
            'stock_status' => $this->stockStatus,
            'max_qty' => $this->maxQty,
            'top_sellers' => $this->topSellers?->toArray(),
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    private function hasNoCriteria(): bool
    {
        return $this->toArray() === [];
    }

    /**
     * @return list<string>
     * @throws BulkUpdateException
     */
    private static function skus(mixed $skus): array
    {
        $list = array_values(array_unique(array_filter(
            array_map(static fn (mixed $sku): string => trim((string)$sku), (array)$skus),
            static fn (string $sku): bool => $sku !== ''
        )));
        if (count($list) > self::MAX_SKUS) {
            throw BulkUpdateException::because(sprintf('A selection takes at most %d SKUs.', self::MAX_SKUS));
        }

        return $list;
    }

    /**
     * @throws BulkUpdateException
     */
    private static function stockStatus(mixed $status): ?string
    {
        if ($status === null || $status === '') {
            return null;
        }
        if (!in_array($status, [self::STOCK_IN, self::STOCK_OUT], true)) {
            throw BulkUpdateException::because('stock_status must be "in_stock" or "out_of_stock".');
        }

        return (string)$status;
    }
}
