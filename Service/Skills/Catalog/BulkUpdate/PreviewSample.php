<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\FieldChange;

/**
 * A few products of a prepared update with their values before and after, for the preview and the
 * confirmation card
 */
class PreviewSample
{
    public const SIZE = 5;

    public const AI_PLACEHOLDER = '(written by AI when the job runs)';

    public function __construct(
        private readonly UpdatePlanner $planner,
        private readonly ProductCatalogInterface $catalog,
        private readonly TextGenerationStep $textGenerationStep,
        private readonly ChangeLabels $labels,
        private readonly StoreValuesInterface $storeValues,
        private readonly DryRunTextsInterface $dryRunTexts
    ) {
    }

    /**
     * The sample as the admin should read it: names instead of ids, labels instead of option values,
     * and for categories only what changes ("added to Gear > Bags"), so the AI shows that and not "3,5,42"
     *
     * @return list<array{sku: string, name: string, changes: list<array<string, mixed>>, skipped: string}>
     */
    public function rows(PreparedUpdate $update): array
    {
        return array_map(
            fn (array $row): array => ['changes' => array_map($this->readable(...), $row['changes'])] + $row,
            $this->planRows($update)
        );
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function readable(array $change): array
    {
        $field = (string)$change['field'];
        $old = isset($change['old']) ? (string)$change['old'] : null;
        $new = isset($change['new']) ? (string)$change['new'] : null;
        $difference = $this->labels->difference($field, $old, $new);

        return [
            'field' => $this->labels->field($field),
            'old' => $this->labels->value($field, $old),
            'new' => $this->labels->value($field, $new),
        ] + ($difference === '' ? [] : ['change' => $difference]) + array_diff_key($change, array_flip(['field', 'old', 'new']));
    }

    /**
     * "Status Enabled → Disabled", and for categories only what changes: a product in many
     * categories would otherwise list them all twice
     *
     * @param array<string, mixed> $change
     */
    private function exampleChange(array $change): string
    {
        $field = (string)$change['field'];
        $old = isset($change['old']) ? (string)$change['old'] : null;
        $new = isset($change['new']) ? (string)$change['new'] : null;
        $difference = $this->labels->difference($field, $old, $new);

        return $difference !== ''
            ? sprintf('%s: %s', $this->labels->field($field), $difference)
            : sprintf('%s %s → %s', $this->labels->field($field), $this->labels->value($field, $old) ?? '(empty)', $this->labels->value($field, $new) ?? '(empty)');
    }

    /**
     * The sample with the values as stored, for the card's lines, which label them themselves
     *
     * @return list<array{sku: string, name: string, changes: list<array<string, mixed>>, skipped: string}>
     */
    private function planRows(PreparedUpdate $update): array
    {
        $dryRun = $update->change->textGeneration === null ? [] : $this->dryRunTexts->forPlan($update->planId);
        $productIds = $dryRun === [] ? array_slice($update->productIds, 0, self::SIZE) : array_keys($dryRun);
        $labels = $this->catalog->labels($productIds);

        return array_map(
            function (int $productId) use ($update, $labels, $dryRun): array {
                $plan = $update->change->textGeneration === null
                    ? $this->planner->plan($productId, $update->change, $update->valuesFor($productId))
                    : $this->textPlan($productId, $update->change, $dryRun[$productId] ?? null);
                $removed = $this->removedStoreValues($productId, $update->change);

                return [
                    'sku' => $labels[$productId]['sku'] ?? (string)$productId,
                    'name' => $labels[$productId]['name'] ?? '',
                    'changes' => array_merge(array_map(static fn (FieldChange $change): array => $change->toArray(), $plan->changes), $removed),
                    'skipped' => $removed === [] ? $plan->skipReason : '',
                ];
            },
            $productIds
        );
    }

    /**
     * The text the dry run wrote, or when there was none, a note that it is written when the job runs
     */
    private function textPlan(int $productId, ProductChange $change, ?DryRunText $dryRun): ProductPlan
    {
        $attribute = (string)$change->textGeneration?->attribute;
        if ($dryRun === null && $this->textGenerationStep->keepsExistingText($productId, $change)) {
            return ProductPlan::skip($productId, 'Keeps its text.');
        }
        if ($dryRun !== null && !$dryRun->isUsable()) {
            return ProductPlan::skip($productId, sprintf('The AI could not write a usable text in two tries: %s', $dryRun->problem));
        }

        $current = $this->catalog->attributeValues($productId, [$attribute], $change->storeId)[$attribute];

        return ProductPlan::changes($productId, [], null, [
            new FieldChange($attribute, $current === null ? null : mb_strimwidth($current, 0, 80, '…'), $dryRun->text ?? self::AI_PLACEHOLDER),
        ]);
    }

    /**
     * What the sample products hold in store views with their own value, so the AI can say what
     * shows there instead of guessing: "24-MB03 in Nederlands (mago_nl): Status Disabled"
     *
     * @return list<array{store_view: string, sku: string, field: string, value: ?string}>
     */
    public function storeViewValues(PreparedUpdate $update): array
    {
        $productIds = array_slice($update->productIds, 0, self::SIZE);
        $labels = $this->catalog->labels($productIds);

        return array_merge([], ...array_map(
            fn (int $productId): array => array_map(
                fn (array $value): array => [
                    'store_view' => $value['store_view'],
                    'sku' => $labels[$productId]['sku'] ?? (string)$productId,
                    'field' => $this->labels->field($value['attribute']),
                    'value' => $this->labels->value($value['attribute'], $value['value']),
                ],
                $this->storeValues->valuesOf($productId, $update->change->attributeCodes())
            ),
            $productIds
        ));
    }

    /**
     * The store view values a change that clears them removes from this product
     *
     * @return list<array{field: string, old: ?string, new: null, store_id: int, store_view: string}>
     */
    private function removedStoreValues(int $productId, ProductChange $change): array
    {
        if (!$change->isClearingStoreValues || $change->storeId !== ProductChange::STORE_ALL) {
            return [];
        }

        return array_map(
            static fn (array $value): array => [
                'field' => $value['attribute'],
                'old' => $value['value'],
                'new' => null,
                'store_id' => $value['store_id'],
                'store_view' => $value['store_view'],
            ],
            $this->storeValues->valuesOf($productId, $change->attributeCodes())
        );
    }

    /**
     * One line per sample product: "SKU-1: price 19.95 → 17.96", and for a store view value that is
     * removed: "Meta Keywords (Dutch (nl)) tas → (uses the default)"
     *
     * @return list<string>
     */
    public function lines(PreparedUpdate $update): array
    {
        return array_map(
            fn (array $row): string => sprintf('Example %s: ', $row['sku']) . ($row['skipped'] !== ''
                ? 'skipped, ' . lcfirst($row['skipped'])
                : implode('; ', array_map(
                    fn (array $change): string => isset($change['store_view'])
                        ? sprintf(
                            '%s (%s) %s → (uses the default)',
                            $this->labels->field($change['field']),
                            $change['store_view'],
                            $this->labels->value($change['field'], $change['old']) ?? '(empty)'
                        )
                        : $this->exampleChange($change),
                    $row['changes']
                ))),
            array_values(array_filter($this->planRows($update), $this->showsSomething(...)))
        );
    }

    /**
     * A text the AI has yet to write says nothing as an example; it is left off the card
     *
     * @param array{changes: list<array<string, mixed>>, skipped: string} $row
     */
    private function showsSomething(array $row): bool
    {
        return $row['skipped'] !== '' || array_filter(
            $row['changes'],
            static fn (array $change): bool => ($change['new'] ?? null) !== self::AI_PLACEHOLDER
        ) !== [];
    }
}
