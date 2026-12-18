<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\FieldChange;

/**
 * Works out what a change does to one product from its current data. The preview uses it for the
 * sample, and the job uses it again right before writing, so the change log keeps the value the
 * product really had.
 *
 * A product that cannot take the whole change is skipped as a whole: a special price period without
 * the special price would be worse than no change.
 */
class UpdatePlanner
{
    private const CATEGORIES_FIELD = 'categories';
    private const MIDNIGHT = ' 00:00:00';

    public function __construct(
        private readonly ProductCatalogInterface $catalog
    ) {
    }

    /**
     * @param array<string, ?string> $itemValues Values for this product only, e.g. from a data file
     */
    public function plan(int $productId, ProductChange $change, array $itemValues = []): ProductPlan
    {
        if (!$this->catalog->exists($productId)) {
            return ProductPlan::skip($productId, 'The product no longer exists.');
        }

        $adjustment = $change->priceAdjustment;
        $current = $this->catalog->attributeValues(
            $productId,
            array_values(array_unique(array_merge($change->attributeCodes(), $adjustment === null ? [] : [$adjustment->basedOn]))),
            $change->storeId
        );

        $targets = array_replace($change->values, $itemValues);
        if ($adjustment !== null) {
            $adjusted = $adjustment->apply($current[$adjustment->basedOn] ?? null);
            if ($adjusted === null) {
                return ProductPlan::skip($productId, sprintf('Has no %s to work from.', $adjustment->basedOn));
            }
            $targets[$adjustment->attribute] = $adjusted;
        }

        $writes = array_filter(
            $targets,
            static fn (?string $value, string $code): bool => !self::isSame($current[$code] ?? null, $value),
            ARRAY_FILTER_USE_BOTH
        );
        [$categoryWrite, $categoryChanges] = $this->planCategories($productId, $change->categoryChange);
        [$tierPriceWrite, $tierPriceChanges] = $this->planTierPrices($productId, $change->tierPriceChange);

        return ProductPlan::changes(
            $productId,
            $writes,
            $categoryWrite,
            array_merge(
                array_values(array_map(
                    static fn (string $code): FieldChange => new FieldChange($code, $current[$code] ?? null, $writes[$code]),
                    array_keys($writes)
                )),
                $categoryChanges,
                $tierPriceChanges
            ),
            $tierPriceWrite
        );
    }

    /**
     * @return array{0: list<int>|null, 1: list<FieldChange>}
     */
    private function planCategories(int $productId, ?CategoryChange $categoryChange): array
    {
        if ($categoryChange === null) {
            return [null, []];
        }

        $current = $this->catalog->categoryIds($productId);
        $target = $categoryChange->apply($current);

        return $current === $target
            ? [null, []]
            : [$target, [new FieldChange(self::CATEGORIES_FIELD, implode(',', $current), implode(',', $target))]];
    }

    /**
     * @return array{0: list<TierPrice>|null, 1: list<FieldChange>}
     */
    private function planTierPrices(int $productId, ?TierPriceChange $tierPriceChange): array
    {
        if ($tierPriceChange === null) {
            return [null, []];
        }

        $current = $this->catalog->tierPrices($productId);
        $target = $tierPriceChange->apply($current);
        $before = TierPriceChange::summary($current);
        $after = TierPriceChange::summary($target);

        return $before === $after
            ? [null, []]
            : [$target, [new FieldChange(ChangeLabels::TIER_PRICES_FIELD, $before, $after)]];
    }

    /**
     * Whether a stored value already is the target: numbers by value, dates with or without midnight
     */
    public static function isSame(?string $current, ?string $target): bool
    {
        if ($current === null || $target === null) {
            return $current === $target;
        }

        if (is_numeric($current) && is_numeric($target)) {
            return (float)$current === (float)$target;
        }

        return $current === $target || $current === $target . self::MIDNIGHT;
    }
}
