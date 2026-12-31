<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * Checks the attributes a bulk update writes and turns each value into what Magento stores: an
 * option label becomes its option id, a price gets two decimals, a date becomes Y-m-d.
 *
 * Some attributes are never written in bulk: identifiers, media, stock, the category list (that is
 * the categories change) and design settings. A unique attribute cannot take one value for many
 * products, so it is refused too.
 */
class AttributeValues
{
    public const REFUSED = [
        'sku', 'url_key', 'url_path', 'category_ids', 'quantity_and_stock_status', 'tier_price',
        'media_gallery', 'image', 'small_image', 'thumbnail', 'swatch_image', 'gallery',
        'has_options', 'required_options', 'created_at', 'updated_at', 'links_purchased_separately',
        'links_title', 'links_exist', 'price_type', 'sku_type', 'weight_type', 'shipment_type',
        'custom_design', 'custom_design_from', 'custom_design_to', 'custom_layout', 'custom_layout_update',
        'custom_layout_update_file', 'page_layout', 'options_container',
    ];

    private const MEDIA_INPUTS = ['media_image', 'gallery', 'image'];
    private const MAX_VARCHAR = 255;
    private const DATE_FORMAT = 'Y-m-d';

    public function __construct(
        private readonly AttributeCatalogInterface $attributes
    ) {
    }

    /**
     * @throws BulkUpdateException
     */
    public function attribute(string $code): AttributeInfo
    {
        $attribute = $this->attributes->find($code);
        if ($attribute === null) {
            throw BulkUpdateException::because(sprintf('There is no product attribute "%s".', $code));
        }
        if (in_array($code, self::REFUSED, true)
            || in_array($attribute->frontendInput, self::MEDIA_INPUTS, true)
            || $attribute->backendType === 'static'
        ) {
            throw BulkUpdateException::because(sprintf('"%s" cannot be changed in bulk.', $code));
        }
        if ($attribute->isUnique) {
            throw BulkUpdateException::because(sprintf('"%s" must be unique per product, so it cannot be set in bulk.', $code));
        }

        return $attribute;
    }

    /**
     * @param array<string, ?string> $values
     * @return array<string, ?string>
     * @throws BulkUpdateException
     */
    public function normalise(array $values): array
    {
        $normalised = [];
        foreach ($values as $code => $value) {
            $normalised[$code] = $this->normaliseValue($this->attribute($code), $value);
        }

        return $normalised;
    }

    /**
     * @throws BulkUpdateException
     */
    private function normaliseValue(AttributeInfo $attribute, ?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            if ($attribute->isRequired) {
                throw BulkUpdateException::because(sprintf('"%s" is required, so it cannot be cleared.', $attribute->code));
            }

            return null;
        }

        return match (true) {
            $attribute->frontendInput === 'multiselect' => $this->optionIds($attribute, $value),
            $attribute->hasOptions() => $this->optionId($attribute, trim($value)),
            $attribute->backendType === 'decimal' => $this->decimal($attribute, $value),
            $attribute->backendType === 'int' => $this->integer($attribute, $value),
            $attribute->backendType === 'datetime' => $this->date($attribute, $value),
            $attribute->backendType === 'varchar' => $this->varchar($attribute, $value),
            default => $value,
        };
    }

    /**
     * @throws BulkUpdateException
     */
    private function optionId(AttributeInfo $attribute, string $value): string
    {
        if (in_array($value, $attribute->options, true)) {
            return $value;
        }

        return $attribute->options[mb_strtolower($value)] ?? throw BulkUpdateException::because(sprintf(
            '"%s" is not an option of %s. Options: %s.',
            $value,
            $attribute->code,
            implode(', ', array_slice(array_keys($attribute->options), 0, 20))
        ));
    }

    /**
     * @throws BulkUpdateException
     */
    private function optionIds(AttributeInfo $attribute, string $value): string
    {
        return implode(',', array_map(
            fn (string $option): string => $this->optionId($attribute, trim($option)),
            explode(',', $value)
        ));
    }

    /**
     * @throws BulkUpdateException
     */
    private function decimal(AttributeInfo $attribute, string $value): string
    {
        if (!is_numeric($value) || (float)$value < 0) {
            throw BulkUpdateException::because(sprintf('%s must be a number of zero or more, not "%s".', $attribute->code, $value));
        }

        return number_format((float)$value, 2, '.', '');
    }

    /**
     * @throws BulkUpdateException
     */
    private function integer(AttributeInfo $attribute, string $value): string
    {
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw BulkUpdateException::because(sprintf('%s must be a whole number, not "%s".', $attribute->code, $value));
        }

        return (string)(int)$value;
    }

    /**
     * @throws BulkUpdateException
     */
    private function date(AttributeInfo $attribute, string $value): string
    {
        $date = \DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, substr(trim($value), 0, 10));
        if ($date === false) {
            throw BulkUpdateException::because(sprintf('%s must be a date as YYYY-MM-DD, not "%s".', $attribute->code, $value));
        }

        return $date->format(self::DATE_FORMAT);
    }

    /**
     * @throws BulkUpdateException
     */
    private function varchar(AttributeInfo $attribute, string $value): string
    {
        if (mb_strlen($value) > self::MAX_VARCHAR) {
            throw BulkUpdateException::because(sprintf('%s takes at most %d characters.', $attribute->code, self::MAX_VARCHAR));
        }

        return $value;
    }
}
