<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeCatalogInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeInfo;

/**
 * A small product attribute set like the sample data has, plus whatever a test adds
 */
final class FakeAttributeCatalog implements AttributeCatalogInterface
{
    /** @var array<string, AttributeInfo> */
    private array $attributes;

    public function __construct()
    {
        $this->attributes = [];
        $defaults = [
            new AttributeInfo('status', 'Status', 'select', 'int', false, true, AttributeInfo::SCOPE_WEBSITE, ['enabled' => '1', 'disabled' => '2'], ['1' => 'Enabled', '2' => 'Disabled']),
            new AttributeInfo('price', 'Price', 'price', 'decimal', false, true, AttributeInfo::SCOPE_GLOBAL),
            new AttributeInfo('special_price', 'Special Price', 'price', 'decimal', false, false, AttributeInfo::SCOPE_GLOBAL),
            new AttributeInfo('cost', 'Cost', 'price', 'decimal', false, false, AttributeInfo::SCOPE_GLOBAL),
            new AttributeInfo('special_from_date', 'Special Price From', 'date', 'datetime', false, false, AttributeInfo::SCOPE_GLOBAL),
            new AttributeInfo('color', 'Color', 'select', 'int', false, false, AttributeInfo::SCOPE_GLOBAL, ['red' => '58', 'black' => '49']),
            new AttributeInfo('material', 'Material', 'multiselect', 'varchar', false, false, AttributeInfo::SCOPE_GLOBAL, ['foam' => '10', 'gel' => '11']),
            new AttributeInfo('meta_title', 'Meta Title', 'text', 'varchar', false, false, AttributeInfo::SCOPE_STORE),
            new AttributeInfo('meta_description', 'Meta Description', 'textarea', 'varchar', false, false, AttributeInfo::SCOPE_STORE),
            new AttributeInfo('description', 'Description', 'textarea', 'text', false, false, AttributeInfo::SCOPE_STORE),
            new AttributeInfo('url_key', 'URL Key', 'text', 'varchar', false, false, AttributeInfo::SCOPE_STORE),
            new AttributeInfo('ean', 'EAN', 'text', 'varchar', true, false, AttributeInfo::SCOPE_GLOBAL),
            new AttributeInfo('image', 'Base Image', 'media_image', 'varchar', false, false, AttributeInfo::SCOPE_STORE),
        ];
        foreach ($defaults as $attribute) {
            $this->attributes[$attribute->code] = $attribute;
        }
    }

    public function find(string $attributeCode): ?AttributeInfo
    {
        return $this->attributes[$attributeCode] ?? null;
    }
}
