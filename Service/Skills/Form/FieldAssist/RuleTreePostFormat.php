<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Form\FieldAssist;

/**
 * Turns a condition tree as RuleConditionBuilder builds it (the REST shape: condition_type,
 * aggregator_type, attribute_name, operator, value, conditions) into the flat shape the cart price
 * rule form posts and Rule::loadPost() reads: "1" for the root, "1--2" for its second child,
 * "1--2--1" for that child's first child, each with type, aggregator, attribute, operator, value.
 */
class RuleTreePostFormat
{
    private const ROOT_ID = '1';
    private const SEPARATOR = '--';

    /**
     * @param array<string, mixed> $tree
     * @return array<string, array<string, string>>
     */
    public function toPost(array $tree): array
    {
        return $this->flatten($tree, self::ROOT_ID);
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, array<string, string>>
     */
    private function flatten(array $node, string $id): array
    {
        $children = array_values(array_filter((array)($node['conditions'] ?? []), 'is_array'));

        // A union, not array_merge(): the ids look numeric ("1") and array_merge() would renumber them
        return array_reduce(
            array_keys($children),
            fn (array $flat, int $index): array => $flat
                + $this->flatten($children[$index], $id . self::SEPARATOR . ($index + 1)),
            [$id => $this->fields($node)]
        );
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, string>
     */
    private function fields(array $node): array
    {
        return array_map(
            static fn (mixed $value): string => (string)$value,
            array_filter([
                'type' => $node['condition_type'] ?? null,
                'aggregator' => $node['aggregator_type'] ?? null,
                'attribute' => $node['attribute_name'] ?? null,
                'operator' => $node['operator'] ?? null,
                'value' => $node['value'] ?? null,
            ], static fn (mixed $value): bool => $value !== null)
        );
    }
}
