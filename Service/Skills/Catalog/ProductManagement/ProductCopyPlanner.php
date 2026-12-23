<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Backend\Sku;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;

/**
 * Check every requested copy before the confirmation card and again before the first save.
 */
class ProductCopyPlanner
{
    public const MAX_COPIES = 10;
    private const FIELDS = ['sku', 'name', 'url_key', 'price', 'status', 'attributes'];

    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly ProductResource $resource,
        private readonly CollectionFactory $collections,
        private readonly ProductCopyAttributes $attributes
    ) {
    }

    /**
     * @param array<string,mixed> $params
     * @return array{source:Product,copies:list<array<string,mixed>>}
     */
    public function plan(array $params): array
    {
        $sku = $this->text($params['source_sku'] ?? null, 'source_sku', Sku::SKU_MAX_LENGTH);
        $requested = $params['copies'] ?? null;
        if (!is_array($requested) || !array_is_list($requested) || !$requested || count($requested) > self::MAX_COPIES) {
            throw new ProductCopyRefused('Give between 1 and ' . self::MAX_COPIES . ' copies per call.');
        }

        $copies = [];
        foreach ($requested as $copy) {
            if (!is_array($copy) || array_diff(array_keys($copy), self::FIELDS)) {
                throw new ProductCopyRefused('Each copy can only contain ' . implode(', ', self::FIELDS) . '.');
            }
            $copies[] = $this->fields($copy);
        }
        $skus = array_column($copies, 'sku');
        $keys = array_column($copies, 'url_key');
        $this->checkDistinct($skus, 'SKU');
        $this->checkDistinct($keys, 'URL key');

        try {
            $source = $this->products->get($sku, true, Store::DEFAULT_STORE_ID, true);
        } catch (NoSuchEntityException) {
            throw new ProductCopyRefused('Source product "' . $sku . '" was not found.');
        }
        if (!$source instanceof Product) {
            throw new ProductCopyRefused('Magento cannot duplicate this product.');
        }
        $type = $source->getTypeId();
        if (array_column($copies, 'price') && (in_array($type, ['configurable', 'grouped'], true)
            || ($type === 'bundle' && !(int)$source->getData('price_type')))) {
            throw new ProductCopyRefused('This product takes its price from its children. Omit price for the copy.');
        }
        if ($skus !== []) {
            $existing = $this->resource->getProductsIdsBySkus($skus);
            if ($existing) {
                throw new ProductCopyRefused('SKU "' . array_key_first($existing) . '" already exists.');
            }
        }
        if ($keys !== []) {
            $this->checkUrlKeys($source, $keys);
        }

        foreach ($copies as $index => $copy) {
            $values = $this->attributes->resolve($source, $copy['attributes']);
            unset($copy['attributes']);
            $copies[$index] = $copy + $values;
        }

        return ['source' => $source, 'copies' => $copies];
    }

    /**
     * @param array<string,mixed> $copy
     * @return array<string,mixed>
     */
    private function fields(array $copy): array
    {
        foreach (['sku' => Sku::SKU_MAX_LENGTH, 'name' => 255, 'url_key' => 255] as $field => $limit) {
            if (array_key_exists($field, $copy)) {
                $copy[$field] = $this->text($copy[$field], $field, $limit);
            }
        }
        if (array_key_exists('price', $copy)) {
            $price = $copy['price'];
            if (!is_numeric($price) || !is_finite((float)$price) || (float)$price < 0) {
                throw new ProductCopyRefused('Price must be a non-negative number.');
            }
            $copy['price'] = (float)$price;
        }
        $copy['status'] = match (array_key_exists('status', $copy) ? $copy['status'] : 'disabled') {
            'enabled' => Status::STATUS_ENABLED,
            'disabled' => Status::STATUS_DISABLED,
            default => throw new ProductCopyRefused('Status must be enabled or disabled.'),
        };
        if (array_key_exists('attributes', $copy) && !is_array($copy['attributes'])) {
            throw new ProductCopyRefused('Give attributes as values keyed by attribute code.');
        }
        $copy['attributes'] ??= [];

        return $copy;
    }

    private function text(mixed $value, string $field, int $limit): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $limit) {
            throw new ProductCopyRefused($field . ' must be non-empty text of at most ' . $limit . ' characters.');
        }
        return trim($value);
    }

    /**
     * @param string[] $values
     */
    private function checkDistinct(array $values, string $label): void
    {
        if (count(array_unique(array_map('mb_strtolower', $values))) !== count($values)) {
            throw new ProductCopyRefused('Each copy needs a different ' . $label . '.');
        }
    }

    /**
     * @param string[] $keys
     */
    private function checkUrlKeys(Product $source, array $keys): void
    {
        foreach ($keys as $key) {
            if ($source->formatUrlKey($key) !== $key || str_contains($key, '/')) {
                throw new ProductCopyRefused('Give a URL key like "blue-shirt", without a path or suffix.');
            }
        }
        $collection = $this->collections->create()
            ->setStoreId(Store::DEFAULT_STORE_ID)
            ->addAttributeToFilter('url_key', ['in' => $keys]);
        if ($source->getWebsiteIds()) {
            $collection->addWebsiteFilter($source->getWebsiteIds());
        }
        if ($collection->getSize()) {
            throw new ProductCopyRefused('A requested URL key is already in use. Choose a different key.');
        }
    }
}
