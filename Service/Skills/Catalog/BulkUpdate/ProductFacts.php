<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\ScopeInterface;

/**
 * Catalog data only: names, descriptions, categories and the attributes the storefront shows. No
 * stock, cost or anything about customers.
 */
class ProductFacts implements ProductFactsInterface
{
    private const MAX_TEXT_LENGTH = 1500;
    private const MAX_ATTRIBUTES = 25;
    private const MAX_CATEGORIES = 10;
    private const LOCALE_PATH = 'general/locale/code';
    private const TEXT_ATTRIBUTES = ['description', 'short_description', 'meta_title', 'meta_description'];

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function facts(int $productId, int $storeId): array
    {
        try {
            $product = $this->productRepository->getById($productId, false, $storeId);
        } catch (NoSuchEntityException) {
            return [];
        }

        return array_filter([
            'name' => (string)$product->getName(),
            'sku' => (string)$product->getSku(),
            'type' => (string)$product->getTypeId(),
            'price' => $product->getPrice() === null ? null : (float)$product->getPrice(),
            'categories' => $this->categories($product),
            'texts' => $this->texts($product),
            'attributes' => $this->attributes($product),
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    public function language(int $storeId): string
    {
        return (string)($storeId === 0
            ? $this->scopeConfig->getValue(self::LOCALE_PATH)
            : $this->scopeConfig->getValue(self::LOCALE_PATH, ScopeInterface::SCOPE_STORE, $storeId));
    }

    /**
     * @return list<string>
     */
    private function categories(ProductInterface $product): array
    {
        if (!$product instanceof Product) {
            return [];
        }

        $collection = $product->getCategoryCollection();
        if ($collection instanceof CategoryCollection) {
            $collection->addAttributeToSelect('name');
        }
        $collection->setPageSize(self::MAX_CATEGORIES);

        return array_values(array_filter(array_map(
            static fn ($category): string => (string)$category->getData('name'),
            $collection->getItems()
        )));
    }

    /**
     * @return array<string, string>
     */
    private function texts(ProductInterface $product): array
    {
        $texts = [];
        foreach (self::TEXT_ATTRIBUTES as $code) {
            $value = $product->getCustomAttribute($code)?->getValue();
            $text = is_string($value) ? trim(html_entity_decode(strip_tags($value))) : '';
            if ($text !== '') {
                $texts[$code] = mb_substr((string)preg_replace('/\s+/', ' ', $text), 0, self::MAX_TEXT_LENGTH);
            }
        }

        return $texts;
    }

    /**
     * @return array<string, string>
     */
    private function attributes(ProductInterface $product): array
    {
        if (!$product instanceof Product) {
            return [];
        }

        $values = [];
        foreach ($product->getAttributes() as $attribute) {
            if (!$attribute instanceof Attribute || !$attribute->getIsVisibleOnFront() || count($values) >= self::MAX_ATTRIBUTES) {
                continue;
            }
            $value = $attribute->getFrontend()->getValue($product);
            if (is_scalar($value) && trim((string)$value) !== '') {
                $values[(string)$attribute->getStoreLabel()] = mb_substr(strip_tags((string)$value), 0, 200);
            }
        }

        return $values;
    }
}
