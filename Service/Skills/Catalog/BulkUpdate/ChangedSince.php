<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\FieldChange;

/**
 * Whether a product still holds what a job wrote. Undo asks it twice: when the undo job is made,
 * and again right before the undo job writes, because the undo job can wait days for approval and
 * an admin may change the product in between.
 */
class ChangedSince
{
    private const CATEGORIES_FIELD = 'categories';

    public function __construct(
        private readonly ProductCatalogInterface $catalog,
        private readonly StoreValuesInterface $storeValues
    ) {
    }

    /**
     * @param list<FieldChange> $changes What the job wrote to this product
     */
    public function isAsLeft(int $productId, int $storeId, array $changes): bool
    {
        if (!$this->catalog->exists($productId)) {
            return false;
        }

        return array_filter(
            $changes,
            fn (FieldChange $change): bool => !$this->isFieldAsLeft($productId, $storeId, $change)
        ) === [];
    }

    private function isFieldAsLeft(int $productId, int $storeId, FieldChange $change): bool
    {
        if ($change->field === ChangeLabels::TIER_PRICES_FIELD) {
            return true;
        }
        if ($change->field === self::CATEGORIES_FIELD) {
            return $this->sortedIds(implode(',', $this->catalog->categoryIds($productId))) === $this->sortedIds((string)$change->newValue);
        }
        if (self::isRemovedStoreValue($change)) {
            return $this->storeValues->ownValueCodes($productId, [$change->field], (int)$change->storeId) === [];
        }

        $current = $this->catalog->attributeValues($productId, [$change->field], $change->storeId ?? $storeId)[$change->field];

        return UpdatePlanner::isSame($current, $change->newValue);
    }

    /**
     * A store view's own value the job removed, so the store view showed the default
     */
    public static function isRemovedStoreValue(FieldChange $change): bool
    {
        return $change->storeId !== null && $change->newValue === null && !$change->isOldInherited;
    }

    private function sortedIds(string $ids): string
    {
        $list = array_map('intval', array_filter(explode(',', $ids)));
        sort($list);

        return implode(',', $list);
    }
}
