<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\FieldChange;

/**
 * Store view values around a product update. A change that asked for it removes the product's own
 * store view values of the attributes it writes, so the new default shows everywhere; each removed
 * value is recorded, so Undo can put it back. A change in one store view notes which old values were
 * not the store view's own, so Undo makes it follow the default again instead of pinning them.
 *
 * Values are removed straight in the attribute tables. The default is written again afterwards, which
 * makes Magento reindex the product also when its indexers run on save.
 */
class StoreValueClearer
{
    /** In the payload of an Undo item: store view values to put back, or to remove (value null) */
    public const STORE_WRITES = 'store_writes';

    private const NOT_PER_STORE = ['categories', ChangeLabels::TIER_PRICES_FIELD];

    public function __construct(
        private readonly StoreValuesInterface $storeValues,
        private readonly ProductCatalogInterface $catalog,
        private readonly ChangeLabels $labels
    ) {
    }

    /**
     * @return list<array{attribute: string, store_id: int, store_view: string, value: ?string}> What was removed
     */
    public function clear(int $productId, ProductChange $change, ProductPlan $plan): array
    {
        if (!$change->isClearingStoreValues || $change->storeId !== ProductChange::STORE_ALL) {
            return [];
        }

        $cleared = $this->storeValues->clear($productId, $change->attributeCodes());
        $this->reindexBy(
            $productId,
            array_values(array_diff(array_unique(array_column($cleared, 'attribute')), array_keys($plan->attributeWrites)))
        );

        return $cleared;
    }

    /**
     * The removed values as changes, for the Change Log and Undo
     *
     * @param list<array{attribute: string, store_id: int, store_view: string, value: ?string}> $cleared
     * @return list<FieldChange>
     */
    public function changes(array $cleared): array
    {
        return array_map(
            static fn (array $entry): FieldChange => new FieldChange($entry['attribute'], $entry['value'], null, $entry['store_id']),
            $cleared
        );
    }

    /**
     * Call before writing. Marks the changes of a single store view whose old value was inherited.
     *
     * @param list<FieldChange> $changes
     * @return list<FieldChange>
     */
    public function withInheritance(int $productId, ProductChange $change, array $changes): array
    {
        if ($change->storeId === ProductChange::STORE_ALL) {
            return $changes;
        }

        $perStore = array_values(array_filter(
            array_map(static fn (FieldChange $fieldChange): string => $fieldChange->field, $changes),
            static fn (string $field): bool => !in_array($field, self::NOT_PER_STORE, true)
        ));
        $own = $perStore === [] ? [] : $this->storeValues->ownValueCodes($productId, $perStore, $change->storeId);

        return array_map(
            static fn (FieldChange $fieldChange): FieldChange => in_array($fieldChange->field, $perStore, true)
                ? new FieldChange($fieldChange->field, $fieldChange->oldValue, $fieldChange->newValue, $change->storeId, !in_array($fieldChange->field, $own, true))
                : $fieldChange,
            $changes
        );
    }

    /**
     * Undo's store view writes: a value goes back into its store view, null makes it follow the default
     *
     * @param list<array{attribute: string, store_id: int, value: ?string}> $writes
     * @return list<FieldChange>
     */
    public function restore(int $productId, array $writes): array
    {
        $changes = [];
        foreach ($writes as $write) {
            $current = $this->catalog->attributeValues($productId, [$write['attribute']], $write['store_id'])[$write['attribute']];
            if ($write['value'] === null) {
                $this->storeValues->clear($productId, [$write['attribute']], $write['store_id']);
                $this->reindexBy($productId, [$write['attribute']]);
            } else {
                $this->catalog->writeAttributes($productId, [$write['attribute'] => $write['value']], $write['store_id']);
            }
            $changes[] = new FieldChange($write['attribute'], $current, $write['value'], $write['store_id']);
        }

        return $changes;
    }

    /**
     * @param list<string> $attributeCodes
     */
    private function reindexBy(int $productId, array $attributeCodes): void
    {
        if ($attributeCodes === []) {
            return;
        }

        $this->catalog->writeAttributes(
            $productId,
            $this->catalog->attributeValues($productId, $attributeCodes, ProductChange::STORE_ALL),
            ProductChange::STORE_ALL
        );
    }

    /**
     * "Removed its own Meta Description in Dutch (nl) and German (de), so the default shows there too."
     *
     * @param list<array{attribute: string, store_id: int, store_view: string, value: ?string}> $cleared
     */
    public function message(array $cleared): string
    {
        if ($cleared === []) {
            return '';
        }

        $byAttribute = [];
        foreach ($cleared as $entry) {
            $byAttribute[$entry['attribute']][] = $entry['store_view'];
        }

        return implode(' ', array_map(
            fn (string $attribute, array $storeViews): string => (string)__(
                'Removed its own %1 in %2, so the default shows there too.',
                $this->labels->field($attribute),
                $this->list(array_values(array_unique($storeViews)))
            ),
            array_keys($byAttribute),
            array_values($byAttribute)
        ));
    }

    /**
     * @param list<string> $names
     */
    private function list(array $names): string
    {
        $last = (string)array_pop($names);

        return $names === [] ? $last : (string)__('%1 and %2', implode(', ', $names), $last);
    }
}
