<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * The parameters preview_update and queue_update share, so both describe a bulk update the same way
 */
final class BulkUpdateParameters
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function update(): array
    {
        return self::selection() + self::change();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function selection(): array
    {
        return [
            'skus' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'Select products by SKU.',
            ],
            'category_ids' => [
                'type' => 'array',
                'items' => ['type' => 'integer'],
                'description' => 'Select products in any of these categories. Find ids with category_data.',
            ],
            'attribute_filters' => [
                'type' => 'array',
                'description' => 'Select products by attribute value. All filters must match. Option attributes take the option label.',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'attribute' => ['type' => 'string', 'description' => 'Attribute code, e.g. color, status, type_id'],
                        'operator' => ['type' => 'string', 'enum' => AttributeFilter::OPERATORS],
                        'value' => ['type' => 'string', 'description' => 'Comma-separated for in and nin; omit for null and notnull'],
                    ],
                ],
            ],
            'stock_status' => [
                'type' => 'string',
                'enum' => [ProductSelection::STOCK_IN, ProductSelection::STOCK_OUT],
                'description' => 'Select products by stock status in the default stock.',
            ],
            'max_qty' => [
                'type' => 'number',
                'description' => 'Select products with at most this quantity in stock, e.g. 0 for sold out.',
            ],
            'top_sellers' => [
                'type' => 'object',
                'description' => 'Select the best sellers of the last days.',
                'properties' => [
                    'days' => ['type' => 'integer', 'description' => 'Look back this many days (default 30)'],
                    'limit' => ['type' => 'integer', 'description' => 'How many products'],
                    'metric' => ['type' => 'string', 'enum' => [TopSellers::METRIC_QTY, TopSellers::METRIC_REVENUE]],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function change(): array
    {
        return [
            'set_values' => [
                'type' => 'object',
                'additionalProperties' => ['type' => 'string'],
                'description' => 'Attribute code => new value for every selected product, e.g. {"status": "Disabled"} '
                    . 'or {"special_from_date": "2026-12-01", "special_to_date": "2026-12-14"}. Option '
                    . 'attributes take the option label. An empty string clears a value.',
            ],
            'adjust_price' => [
                'type' => 'object',
                'description' => 'Work out a price per product from another price of that product, e.g. '
                    . 'special_price = price minus 10%: {"attribute": "special_price", "based_on": "price", "percent": -10}.',
                'properties' => [
                    'attribute' => ['type' => 'string', 'enum' => PriceAdjustment::PRICE_ATTRIBUTES],
                    'based_on' => ['type' => 'string', 'enum' => PriceAdjustment::PRICE_ATTRIBUTES],
                    'percent' => ['type' => 'number', 'description' => 'Percentage to add; negative for a discount'],
                    'amount' => ['type' => 'number', 'description' => 'Amount to add; negative to subtract'],
                ],
            ],
            'categories' => [
                'type' => 'object',
                'description' => 'Change the categories of every selected product.',
                'properties' => [
                    'mode' => ['type' => 'string', 'enum' => [CategoryChange::MODE_ADD, CategoryChange::MODE_REMOVE, CategoryChange::MODE_REPLACE]],
                    'category_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                ],
            ],
            'tier_prices' => [
                'type' => 'object',
                'description' => 'Price breaks for buying more: replace them all, add to them, or remove all.',
                'properties' => [
                    'mode' => ['type' => 'string', 'enum' => [TierPriceChange::MODE_REPLACE, TierPriceChange::MODE_ADD, TierPriceChange::MODE_REMOVE_ALL]],
                    'prices' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'qty' => ['type' => 'number', 'description' => 'From this quantity on'],
                                'price' => ['type' => 'number', 'description' => 'Fixed price per item'],
                                'percent_off' => ['type' => 'number', 'description' => 'Or a discount on the regular price'],
                                'customer_group' => ['type' => 'string', 'description' => 'Customer group code; omit for all groups'],
                            ],
                        ],
                    ],
                ],
            ],
            'values_from_file' => [
                'type' => 'object',
                'description' => 'Give each product its own value from a data file the admin attached, e.g. new cost '
                    . 'prices from a supplier list. The products are the SKUs in the file; the values are read from '
                    . 'the file, never pass them yourself. Use the column names from the "[Data file #..." reference.',
                'properties' => [
                    'file_id' => ['type' => 'integer'],
                    'sku_column' => ['type' => 'string', 'description' => 'Column that holds the SKU'],
                    'value_column' => ['type' => 'string', 'description' => 'Column that holds the new value'],
                    'attribute' => ['type' => 'string', 'description' => 'Attribute code the value goes into, e.g. cost'],
                ],
            ],
            'generate_text' => [
                'type' => 'object',
                'description' => 'Have the AI write a text for every selected product, e.g. a meta description. '
                    . 'Runs on its own, without other changes. The AI sees only that product\'s catalog data.',
                'properties' => [
                    'attribute' => ['type' => 'string', 'description' => 'Text attribute, e.g. meta_description, meta_title, short_description'],
                    'instructions' => ['type' => 'string', 'description' => 'The merchant\'s instructions: tone, what to mention, keywords'],
                    'overwrite' => ['type' => 'boolean', 'description' => 'Replace existing text. Default false: only empty ones are written'],
                    'review' => [
                        'type' => 'boolean',
                        'description' => 'Only true when the admin asks to see or approve the texts before they are saved. '
                            . 'Leave it out otherwise: the job then saves the first 10, pauses so the admin can check them, '
                            . 'and does the rest after Resume.',
                    ],
                    'max_length' => [
                        'type' => 'integer',
                        'description' => 'Only when the admin asks for a length. Leave it out otherwise: the field\'s own limit '
                            . '(e.g. 160 for a meta description) already applies.',
                    ],
                ],
            ],
            'store_id' => [
                'type' => 'integer',
                'description' => 'Store view to change the values in. 0 (default) changes the default values for '
                    . 'all store views. Global attributes such as price are always changed for all store views.',
            ],
            'clear_store_values' => [
                'type' => 'boolean',
                'description' => 'Only with store_id 0, and only when the admin chose it after the preview listed '
                    . 'store_view_values: also remove the products\' own values in those store views, so they show the new '
                    . 'default value. Default false: store views with their own value keep it.',
            ],
        ];
    }
}
