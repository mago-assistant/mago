<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * A product selection in words: "products in Bags (4) with Color = Red and at most 0 in stock"
 */
class SelectionDescriber
{
    private const MAX_SKUS_SHOWN = 5;

    private const OPERATORS = [
        'eq' => '=', 'neq' => 'is not', 'in' => 'is one of', 'nin' => 'is none of', 'like' => 'contains',
        'gt' => '>', 'lt' => '<', 'gteq' => '≥', 'lteq' => '≤', 'null' => 'is empty', 'notnull' => 'is not empty',
    ];

    public function __construct(
        private readonly ChangeLabels $labels
    ) {
    }

    public function describe(ProductSelection $selection): string
    {
        $parts = array_filter([
            $selection->topSellers === null ? null : $this->topSellers($selection->topSellers),
            $selection->skus === [] ? null : $this->skus($selection->skus),
            $selection->categoryIds === [] ? null : (string)__('in %1', $this->labels->categories($selection->categoryIds)),
            ...array_map($this->filter(...), $selection->attributeFilters),
            match ($selection->stockStatus) {
                ProductSelection::STOCK_IN => (string)__('in stock'),
                ProductSelection::STOCK_OUT => (string)__('out of stock'),
                default => null,
            },
            $this->maxQty($selection->maxQty),
        ]);

        $description = implode(', ', $parts);

        return $selection->topSellers === null ? (string)__('products %1', $description) : $description;
    }

    private function maxQty(?float $maxQty): ?string
    {
        if ($maxQty === null) {
            return null;
        }

        return $maxQty <= 0
            ? (string)__('that are out of stock (0 or less)')
            : (string)__('with %1 or fewer in stock', rtrim(rtrim(number_format($maxQty, 2, '.', ''), '0'), '.'));
    }

    private function topSellers(TopSellers $topSellers): string
    {
        return (string)($topSellers->metric === TopSellers::METRIC_REVENUE ? __('the %1 best sellers by revenue of the last %2 days',
            $topSellers->limit,
            $topSellers->days) : __('the %1 best sellers by quantity of the last %2 days',
            $topSellers->limit,
            $topSellers->days));
    }

    /**
     * @param list<string> $skus
     */
    private function skus(array $skus): string
    {
        $shown = implode(', ', array_slice($skus, 0, self::MAX_SKUS_SHOWN));

        return count($skus) > self::MAX_SKUS_SHOWN
            ? (string)__('with SKU %1 and %2 more', $shown, count($skus) - self::MAX_SKUS_SHOWN)
            : (string)__('with SKU %1', $shown);
    }

    private function filter(AttributeFilter $filter): string
    {
        $value = is_array($filter->value) ? implode(', ', $filter->value) : (string)$filter->value;

        return trim(sprintf(
            'with %s %s %s',
            $this->labels->field($filter->attributeCode),
            self::OPERATORS[$filter->operator] ?? $filter->operator,
            $value
        ));
    }
}
