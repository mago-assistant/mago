<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\ProductManagement;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Model\Entity\Attribute\Source\SourceInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\ProductCopyAttributes;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\ProductCopyRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProductCopyAttributesTest extends TestCase
{
    #[Test]
    public function itAcceptsExistingOptionIdsAndLabelsAndKeepsZeroValues(): void
    {
        $product = $this->product([
            'color' => $this->attribute('color', 'select', [31 => 'Blue']),
            'size' => $this->attribute('size', 'select', [21 => 'M', 22 => '21']),
            'features' => $this->attribute('features', 'multiselect', [17 => 'Soft', 18 => 'Warm']),
            'organic' => $this->attribute('organic', 'boolean', [0 => 'No', 1 => 'Yes']),
            'description' => $this->attribute('description', 'textarea', [], false),
        ]);
        $values = (new ProductCopyAttributes())->resolve($product, [
            'color' => ' blue ', 'size' => 21, 'features' => ['Soft', '18', 17], 'organic' => false,
            'description' => 'A blue shirt',
        ]);
        self::assertSame([
            'color' => '31', 'size' => '21', 'features' => '17,18', 'organic' => '0',
            'description' => 'A blue shirt',
        ], $values);
    }

    public static function refusedAttributes(): iterable
    {
        yield 'internal model data' => ['entity_id', 3];
        yield 'change scope' => ['website_ids', [2]];
        yield 'missing from set' => ['unknown', 'text'];
        yield 'design permission' => ['custom_layout_update', 'text'];
        yield 'status must use its own field' => ['status', 1];
        yield 'unknown option' => ['color', 'Green'];
        yield 'ambiguous label' => ['color', 'blue'];
        yield 'numeric label conflicts with an option ID' => ['size', '42'];
        yield 'wrong input shape' => ['color', ['Blue']];
        yield 'unsupported input' => ['image', 'photo.jpg'];
        yield 'hidden field' => ['hidden', 'text'];
        yield 'wrong product type' => ['downloadable_only', 'text'];
    }

    #[Test]
    #[DataProvider('refusedAttributes')]
    public function itRefusesInapplicableFieldsAndInvalidOptions(string $code, mixed $value): void
    {
        $product = $this->product([
            'custom_layout_update' => $this->attribute('custom_layout_update', 'textarea', [], false),
            'status' => $this->attribute('status', 'select', [1 => 'Enabled'], false),
            'color' => $this->attribute('color', 'select', [31 => 'Blue', 32 => 'BLUE']),
            'size' => $this->attribute('size', 'select', [42 => '40', 43 => '42']),
            'image' => $this->attribute('image', 'media_image'),
            'hidden' => $this->attribute('hidden', 'text', visible: false),
            'downloadable_only' => $this->attribute('downloadable_only', 'text', types: ['downloadable']),
        ]);

        $this->expectException(ProductCopyRefused::class);
        $this->expectExceptionMessage($code);
        (new ProductCopyAttributes())->resolve($product, [$code => $value]);
    }

    private function product(array $attributes): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getAttributes')->willReturn($attributes);
        $product->method('getData')->willReturn('simple');
        return $product;
    }

    private function attribute(
        string $code,
        string $input,
        array $options = [],
        bool $custom = true,
        bool $visible = true,
        array $types = []
    ): Attribute {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('getAttributeCode')->willReturn($code);
        $attribute->method('getIsVisible')->willReturn($visible);
        $attribute->method('getApplyTo')->willReturn($types);
        $attribute->method('getIsUserDefined')->willReturn($custom);
        $attribute->method('getFrontendInput')->willReturn($input);
        $source = $this->createStub(SourceInterface::class);
        $rows = [];
        foreach ($options as $id => $label) {
            $rows[] = ['value' => $id, 'label' => $label];
        }
        $source->method('getAllOptions')->willReturn($rows);
        $attribute->method('getSource')->willReturn($source);
        return $attribute;
    }
}
