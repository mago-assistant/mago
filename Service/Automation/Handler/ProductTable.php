<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Handler;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductCatalogInterface;

/**
 * A list of products as an answer table, for an automation's message: SKU and name, at most a
 * screenful, with how many more there are
 */
class ProductTable
{
    public const MAX_ROWS = 20;

    public function __construct(
        private readonly ProductCatalogInterface $catalog
    ) {
    }

    public const MAX_NAMED = 5;

    /**
     * "31 products (278 including their sizes and colours)": counted as a shopper sees them
     *
     * @param list<int> $productIds
     */
    public function count(array $productIds): string
    {
        $all = count($productIds);
        $visible = count($this->groups($productIds));
        if ($visible === $all) {
            return (string)($all === 1 ? __('1 product', $all) : __('%1 products', $all));
        }

        return (string)($visible === 1 ? __('1 product (%2 including its sizes and colours)',
            $visible,
            $all) : __('%1 products (%2 including their sizes and colours)',
            $visible,
            $all));
    }

    /**
     * The first few products by SKU and name, for a one-line summary: "24-MB01 Joust Duffle Bag, ... and 12 more"
     *
     * @param list<int> $productIds
     */
    public function names(array $productIds): string
    {
        $groups = $this->groups($productIds);
        $named = implode(', ', array_map(
            static fn (array $row): string => trim($row['sku'] . ' ' . $row['name']),
            $this->rows(array_slice($groups, 0, self::MAX_NAMED, true))
        ));
        $more = count($groups) - self::MAX_NAMED;

        return $more > 0 ? (string)__('%1 and %2 more', $named, $more) : $named;
    }

    /**
     * @param list<int> $productIds
     */
    public function markdown(array $productIds): string
    {
        $groups = $this->groups($productIds);
        $shown = count($groups) === self::MAX_ROWS + 1 ? count($groups) : self::MAX_ROWS;
        $table = [
            'type' => 'table',
            'columns' => [['key' => 'sku', 'label' => (string)__('SKU')], ['key' => 'name', 'label' => (string)__('Product')]],
            'rows' => $this->rows(array_slice($groups, 0, $shown, true)),
        ];
        $more = count($groups) - $shown;

        return "```mago\n" . json_encode($table, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n```"
            . ($more > 0 ? "\n\n" . (string)__('And %1 more.', $more) : '');
    }

    /**
     * The products as a shopper sees them: each size or colour under its configurable product. One
     * query, however long the list.
     *
     * @param list<int> $productIds
     * @return array<int, list<int>> shown product id => the ids in the list it stands for
     */
    private function groups(array $productIds): array
    {
        $parents = $this->catalog->parentIds($productIds);
        $groups = [];
        foreach ($productIds as $productId) {
            $groups[$parents[$productId] ?? $productId][] = $productId;
        }

        return $groups;
    }

    /**
     * SKU and name of the shown products only: a list of thousands looks up the few it shows
     *
     * @param array<int, list<int>> $groups
     * @return list<array{sku: string, name: string}>
     */
    private function rows(array $groups): array
    {
        $labels = $this->catalog->labels(array_keys($groups));

        return array_values(array_map(
            static function (int $productId, array $members) use ($labels): array {
                $variants = count(array_diff($members, [$productId]));
                $label = $labels[$productId] ?? ['sku' => (string)$productId, 'name' => ''];

                return [
                    'sku' => $label['sku'],
                    'name' => $variants === 0 ? $label['name'] : (string)($variants === 1 ? __('%1 (1 size or colour)',
                        $label['name'],
                        $variants) : __('%1 (%2 sizes and colours)',
                        $label['name'],
                        $variants)),
                ];
            },
            array_keys($groups),
            array_values($groups)
        ));
    }
}
