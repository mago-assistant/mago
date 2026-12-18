<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Api\Job\FieldLabelInterface;

/**
 * The names a merchant knows for what a bulk update touches: "Meta Description" for meta_description,
 * the category name for an id, the store view name, "Dutch (Netherlands)" for nl_NL.
 */
class ChangeLabels implements FieldLabelInterface
{
    private const DECIMAL = 'decimal';
    private const MIN_DECIMALS = 2;
    private const MAX_DECIMALS = 6;

    public const CATEGORIES_FIELD = 'categories';
    public const TIER_PRICES_FIELD = 'tier_price';

    public function __construct(
        private readonly AttributeCatalogInterface $attributes,
        private readonly CategoryNamesInterface $categoryNames,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function field(string $code): string
    {
        if ($code === self::CATEGORIES_FIELD) {
            return (string)__('Categories');
        }
        if ($code === self::TIER_PRICES_FIELD) {
            return (string)__('Tier prices');
        }

        $label = $this->attributes->find($code)?->label ?? '';

        return $label === '' ? $code : $label;
    }

    public function difference(string $code, ?string $before, ?string $after): string
    {
        return $code === self::CATEGORIES_FIELD ? $this->categoryDifference($before, $after) : '';
    }

    public function value(string $code, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($code === self::CATEGORIES_FIELD) {
            return $value === '' ? null : $this->categories(array_values(array_map('intval', explode(',', $value))));
        }

        $attribute = $this->attributes->find($code);
        if ($attribute?->backendType === self::DECIMAL && is_numeric($value)) {
            return self::decimal($value);
        }
        $labels = $attribute?->optionLabels ?? [];
        if ($labels === []) {
            return $value;
        }

        return implode(', ', array_map(static fn (string $id): string => $labels[$id] ?? $id, explode(',', $value)));
    }

    /**
     * @param list<int> $categoryIds
     */
    public function categories(array $categoryIds): string
    {
        $names = $this->categoryNames->names($categoryIds);

        return implode(', ', array_filter(array_map(
            static fn (int $id): string => $names[$id] ?? (string)__('category %1', $id),
            $categoryIds
        )));
    }

    /**
     * Only what a category change did: "added to Gear > Bags; removed from Sale"
     */
    public function categoryDifference(?string $before, ?string $after): string
    {
        $old = $this->ids($before);
        $new = $this->ids($after);
        $added = $this->categories(array_values(array_diff($new, $old)));
        $removed = $this->categories(array_values(array_diff($old, $new)));

        return implode('; ', array_filter([
            $added === '' ? '' : (string)__('added to %1', $added),
            $removed === '' ? '' : (string)__('removed from %1', $removed),
        ]));
    }

    /**
     * @return list<int>
     */
    private function ids(?string $list): array
    {
        return $list === null || $list === '' ? [] : array_values(array_map('intval', explode(',', $list)));
    }

    /**
     * A decimal as the database stores it ("21.500000") the way a merchant writes it: "21.50"
     */
    private static function decimal(string $value): string
    {
        $trimmed = rtrim(rtrim(number_format((float)$value, self::MAX_DECIMALS, '.', ''), '0'), '.');
        $decimals = strlen(substr(strrchr($trimmed, '.') ?: '', 1));

        return number_format((float)$value, max(self::MIN_DECIMALS, $decimals), '.', '');
    }

    /**
     * Whether every one of these attributes has one value for all store views, so no store view can
     * keep a value of its own
     *
     * @param list<string> $attributeCodes
     */
    public function isGlobal(array $attributeCodes): bool
    {
        return $attributeCodes !== [] && array_filter(
            $attributeCodes,
            fn (string $code): bool => $this->attributes->find($code)?->scope !== AttributeInfo::SCOPE_GLOBAL
        ) === [];
    }

    public function scope(int $storeId): string
    {
        if ($storeId === ProductChange::STORE_ALL) {
            return (string)__('all store views, except those with their own value');
        }

        try {
            return (string)__('store view "%1"', $this->storeManager->getStore($storeId)->getName());
        } catch (NoSuchEntityException) {
            return (string)__('store view %1', $storeId);
        }
    }

    public static function language(string $locale): string
    {
        $name = class_exists(\Locale::class) ? (string)\Locale::getDisplayName($locale, 'en') : '';

        return $name === '' ? $locale : $name;
    }
}
