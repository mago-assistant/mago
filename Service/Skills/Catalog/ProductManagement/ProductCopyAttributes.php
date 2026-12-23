<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;

/**
 * Only product attributes from the source set may reach the copy. A model also accepts
 * internal fields such as entity_id, website_ids and extension_attributes as data keys.
 */
class ProductCopyAttributes
{
    private const EDITABLE_FIELDS = [
        'description', 'short_description', 'weight', 'visibility', 'tax_class_id', 'country_of_manufacture',
        'meta_title', 'meta_keyword', 'meta_description', 'special_price', 'special_from_date', 'special_to_date',
        'news_from_date', 'news_to_date', 'msrp', 'msrp_display_actual_price_type',
    ];

    /**
     * @param array<array-key,mixed> $values
     * @return array<string,string>
     */
    public function resolve(Product $source, array $values): array
    {
        if ($values === []) {
            return [];
        }

        $attributes = $source->getAttributes();
        $resolved = [];
        foreach ($values as $code => $value) {
            $attribute = $attributes[$code] ?? null;
            if (!is_string($code) || !$attribute instanceof Attribute
                || !$this->isEditable($attribute, $source->getData('type_id'))) {
                throw new ProductCopyRefused('Attribute "' . $code . '" cannot be set on a copy of this product.');
            }
            $resolved[$code] = $this->resolveValue($attribute, $value);
        }
        return $resolved;
    }

    private function isEditable(Attribute $attribute, string $type): bool
    {
        $types = $attribute->getApplyTo();
        return $attribute->getIsVisible()
            && !$attribute->isStatic()
            && (!$types || in_array($type, $types, true))
            && ($attribute->getIsUserDefined() || in_array($attribute->getAttributeCode(), self::EDITABLE_FIELDS, true))
            && in_array($attribute->getFrontendInput(), [
                'text', 'textarea', 'date', 'datetime', 'price', 'weight', 'select', 'boolean', 'multiselect',
            ], true);
    }

    private function resolveValue(Attribute $attribute, mixed $value): string
    {
        $code = $attribute->getAttributeCode();
        $input = $attribute->getFrontendInput();
        if ($input === 'multiselect') {
            if (!is_array($value) || !array_is_list($value) || !$value) {
                throw new ProductCopyRefused('Give a list of options for "' . $code . '".');
            }
            $ids = array_map(fn (mixed $item): string => $this->optionId($attribute, $item), $value);
            return implode(',', array_unique($ids));
        }
        if ($input === 'select' || $input === 'boolean') {
            return $this->optionId($attribute, is_bool($value) && $input === 'boolean' ? (int)$value : $value);
        }
        if (!is_scalar($value) || is_bool($value) || (trim((string)$value) === '' && $attribute->getIsRequired())) {
            throw new ProductCopyRefused('Give a valid value for "' . $code . '".');
        }
        if (in_array($attribute->getBackendType(), ['int', 'decimal'], true)
            && (!is_numeric($value) || !is_finite((float)$value))) {
            throw new ProductCopyRefused('Give a number for "' . $code . '".');
        }
        return (string)$value;
    }

    private function optionId(Attribute $attribute, mixed $value): string
    {
        $code = $attribute->getAttributeCode();
        $wanted = is_int($value) || is_string($value) ? trim((string)$value) : '';
        $label = mb_strtolower($wanted);
        $matches = [];
        foreach ($attribute->getSource()->getAllOptions() as $option) {
            if (!is_scalar($option['value']) || (string)$option['value'] === '' || $wanted === '') {
                continue;
            }
            // A numeric size label can also be the ID of a different size. Integers mean IDs.
            if ((string)$option['value'] === $wanted
                || (is_string($value) && mb_strtolower(trim((string)$option['label'])) === $label)) {
                $matches[] = (string)$option['value'];
            }
        }
        if (count($matches) !== 1) {
            throw new ProductCopyRefused('Unknown or ambiguous option for "' . $code
                . '". Use get_attribute_options to choose an existing option ID.');
        }
        return $matches[0];
    }
}
