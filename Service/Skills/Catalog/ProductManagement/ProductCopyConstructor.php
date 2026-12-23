<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\CopyConstructorInterface;

/**
 * Apply the approved changes before Magento's first save so links, inventory and observers
 * see the final SKU. The core copier generates the URL key after this step.
 */
final class ProductCopyConstructor implements CopyConstructorInterface
{
    private ?Product $duplicate = null;

    /**
     * @param array<string,mixed> $values
     */
    public function __construct(
        private readonly CopyConstructorInterface $original,
        private readonly array $values
    ) {
    }

    public function build(Product $product, Product $duplicate): void
    {
        $this->duplicate = $duplicate;
        $this->original->build($product, $duplicate);
        $duplicate->setWebsiteIds($product->getWebsiteIds());
        $duplicate->setData('category_ids', $product->getCategoryIds());
        foreach (['meta_title', 'meta_keyword', 'meta_description'] as $field) {
            $duplicate->setData($field, $product->getData($field));
        }
        $duplicate->addData($this->values);
    }

    /**
     * Magento records the new files during save, even if a later observer throws before copy() returns.
     *
     * @return string[]
     */
    public function copiedImages(): array
    {
        return $this->duplicate?->getData('media_gallery')['duplicate'] ?? [];
    }
}
