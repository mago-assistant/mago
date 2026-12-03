<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Marketing\CatalogPriceRules;

/**
 * The rule fields create_rule and update_rule share: their parameter schema and the discount
 * types by the name the model uses and the simple_action Magento saves.
 */
class RuleFields
{
    public const DISCOUNT_TYPES = [
        'percent' => 'by_percent',
        'fixed' => 'by_fixed',
        'to_percent' => 'to_percent',
        'to_fixed' => 'to_fixed',
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function schema(): array
    {
        return [
            'name' => [
                'type' => 'string',
                'description' => 'Rule name; required for create_rule, never empty',
            ],
            'discount_type' => [
                'type' => 'string',
                'description' => 'Discount type: "percent", "fixed", "to_percent", or "to_fixed"; required for '
                    . 'create_rule',
            ],
            'discount_amount' => [
                'type' => 'number',
                'description' => 'Discount amount, greater than 0. For "percent" and "to_percent" '
                    . 'this is a percentage and must be at most 100. Required for create_rule.',
            ],
            'from_date' => [
                'type' => 'string',
                'description' => 'Start date (YYYY-MM-DD). In update_rule an empty string removes it.',
            ],
            'to_date' => [
                'type' => 'string',
                'description' => 'End date (YYYY-MM-DD). In update_rule an empty string removes it.',
            ],
            'website_ids' => [
                'type' => 'array',
                'description' => 'Website IDs the rule applies on. create_rule: all websites when left out; '
                    . 'update_rule: unchanged when left out.',
            ],
            'customer_group_ids' => [
                'type' => 'array',
                'description' => 'Customer group IDs the rule applies to. create_rule: all groups when left out; '
                    . 'update_rule: unchanged when left out.',
            ],
            'category_ids' => [
                'type' => 'array',
                'description' => 'Category IDs to restrict the rule to. Always has to hold, also when '
                    . 'conditions_match is "any". In update_rule it replaces the conditions, like conditions.',
            ],
            'conditions' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'attribute' => ['type' => 'string'],
                        'operator' => ['type' => 'string', 'enum' => ['is', 'is_not']],
                        'values' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['attribute', 'values'],
                ],
                'description' => 'Product conditions (at most ' . RuleConditions::MAX_CONDITIONS
                    . '). attribute is a product attribute code or admin label, "sku", or "category" '
                    . '(values are category IDs). values are option labels as the admin sees them, SKUs, '
                    . 'or yes/no; several values mean "is one of". operator is "is" (default) or "is_not". '
                    . 'In update_rule they replace all existing conditions; an empty list changes nothing.',
            ],
            'conditions_match' => [
                'type' => 'string',
                'enum' => [RuleConditionSet::MATCH_ALL, RuleConditionSet::MATCH_ANY],
                'description' => 'Whether all conditions must hold or at least one (default: all)',
            ],
            'priority' => [
                'type' => 'integer',
                'description' => 'Rule priority / sort order. create_rule: 0 when left out.',
            ],
            'stop_further_rules' => [
                'type' => 'boolean',
                'description' => 'Stop processing subsequent rules. create_rule: false when left out.',
            ],
        ];
    }
}
