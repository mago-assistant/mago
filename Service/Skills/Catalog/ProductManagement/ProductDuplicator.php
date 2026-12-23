<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement;

use Magento\Catalog\Api\Data\ProductExtensionInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Attribute\ScopeOverriddenValue;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\CopierFactory;
use Magento\Catalog\Model\Product\CopyConstructor\Composite;
use Magento\Catalog\Model\Product\CopyConstructor\CrossSell;
use Magento\Catalog\Model\Product\CopyConstructor\Related;
use Magento\Catalog\Model\Product\CopyConstructor\UpSell;
use Magento\Catalog\Model\Product\CopyConstructorFactory;
use Magento\Catalog\Model\Product\CopyConstructorInterface;
use Magento\Catalog\Model\Product\LinkTypeProvider;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Link as LinkResource;
use Magento\CatalogInventory\Model\Product\CopyConstructor\CatalogInventory;
use Magento\Store\Model\Store;
use Magento\UrlRewrite\Model\UrlPersistInterface;

class ProductDuplicator
{
    public function __construct(
        private readonly CopierFactory $copiers,
        private readonly CopyConstructorFactory $constructors,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductResource $resource,
        private readonly ScopeOverriddenValue $overrides,
        private readonly UrlPersistInterface $rewrites,
        private readonly ProductCopyImages $images,
        private readonly LinkTypeProvider $linkTypes,
        private readonly LinkResource $links,
        private readonly ?CopyConstructorInterface $adminConstructor = null
    ) {
    }

    /**
     * The copier saves before duplicating custom options. Keep those writes and every
     * requested copy in the same transaction, including changes to generated URL keys.
     *
     * @param list<array<string,mixed>> $copies Validated product fields from ProductCopyPlanner
     * @return list<array{id:int,sku:string,name:string,status:string,url_key:string}>
     */
    public function duplicate(Product $source, array $copies): array
    {
        $constructor = $this->adminConstructor ?? $this->constructorForApi($source->getData('type_id'));
        $connection = $this->resource->getConnection();
        $level = $connection->getTransactionLevel();
        $created = [];
        $attempts = [];
        // A plain copy should not claim a SKU or URL key requested later in the batch.
        $named = array_filter($copies, static fn (array $copy): bool => isset($copy['sku']) || isset($copy['url_key']));
        $this->resource->beginTransaction();
        try {
            foreach ($named + $copies as $index => $values) {
                $attempt = new ProductCopyConstructor($constructor, $values);
                $attempts[] = $attempt;
                $copier = $this->copiers->create(['copyConstructor' => $attempt]);
                $copy = $copier->copy($this->sourceForCopy($source));
                if (isset($values['sku']) && $copy->getSku() !== $values['sku']) {
                    throw new ProductCopyRefused('SKU "' . $values['sku'] . '" is no longer available.');
                }
                $this->inheritChanges($source, $copy, $values);

                $saved = $this->loadCopy((int)$copy->getId(), $values['url_key'] ?? null);
                $this->saveLinks($copy);
                $created[$index] = [
                    'id' => (int)$saved->getId(),
                    'sku' => (string)$saved->getSku(),
                    'name' => (string)$saved->getName(),
                    'status' => (int)$saved->getStatus() === Status::STATUS_ENABLED ? 'enabled' : 'disabled',
                    'url_key' => (string)$saved->getData('url_key'),
                ];
            }
            $this->resource->commit();
        } catch (\Throwable $e) {
            while ($connection->getTransactionLevel() > $level) {
                $this->resource->rollBack();
            }
            foreach ($attempts as $attempt) {
                $this->images->removeUnused($attempt->copiedImages());
            }
            throw $e;
        }

        ksort($created);
        return array_values($created);
    }

    /**
     * The copy constructors populate link data keyed by child ID. A model save outside
     * the admin form does not turn these arrays into product links or grouped children.
     */
    private function saveLinks(Product $copy): void
    {
        $fields = [
            'related' => 'related_link_data',
            'upsell' => 'up_sell_link_data',
            'crosssell' => 'cross_sell_link_data',
            'associated' => 'grouped_link_data',
        ];
        $types = $this->linkTypes->getLinkTypes();
        foreach ($fields as $type => $field) {
            $links = $copy->getData($field);
            if (!$links) {
                continue;
            }
            foreach ($links as $childId => $data) {
                $links[$childId] = ['product_id' => $childId] + $data;
            }
            $this->links->saveProductLinks($copy->getData($this->resource->getLinkField()), $links, $types[$type]);
        }
    }

    private function loadCopy(int $id, ?string $urlKey): Product
    {
        // Reload without is_duplicate before saving a URL change, or Magento copies the images again.
        $saved = $this->products->getById($id, true, Store::DEFAULT_STORE_ID, true);
        if (!$saved instanceof Product) {
            throw new ProductCopyRefused('Magento could not load the duplicated product.');
        }
        if ($urlKey !== null && $saved->getData('url_key') !== $urlKey) {
            // This new product's temporary URLs must not become redirects. Magento may
            // generate the same temporary key again for the next copy in this batch.
            $this->rewrites->deleteByData(['entity_type' => 'product', 'entity_id' => $id]);
            $saved->setData('url_key', $urlKey);
            $saved->setData('url_path', null);
            $saved->setData('save_rewrites_history', false);
            $this->resource->save($saved);
        }
        return $saved;
    }

    /**
     * The copier also copies store-specific rows. Inherit the new default for changed fields
     * only, so an enabled storefront override cannot publish a disabled copy.
     *
     * @param array<string,mixed> $values
     */
    private function inheritChanges(Product $source, Product $copy, array $values): void
    {
        // Even a plain copy has a new URL. Store views must use the key Magento routed for it.
        unset($values['sku']);
        $values['url_key'] = $values['url_path'] = null;
        foreach ($source->getStoreIds() as $storeId) {
            foreach (array_keys($values) as $code) {
                if ($this->overrides->containsValue(ProductInterface::class, $source, $code, $storeId)) {
                    $copy->setStoreId($storeId);
                    $copy->setData($code, null);
                    $this->resource->saveAttribute($copy, $code);
                }
            }
        }
        $copy->setStoreId(Store::DEFAULT_STORE_ID);
    }

    /**
     * The copier clears the stock item and can replace bundle options on the extension object.
     * Keep each copy independent of the source cached by the product repository.
     */
    private function sourceForCopy(Product $source): Product
    {
        $product = clone $source;
        $product->unsetData('quantity_and_stock_status');
        $extension = $source->getExtensionAttributes();
        if ($extension instanceof ProductExtensionInterface) {
            $product->setExtensionAttributes(clone $extension);
        }
        return $product;
    }

    /**
     * Magento only wires its copy constructors in adminhtml. REST and CLI also need the
     * standard link and inventory handlers, plus the handler for the source product type.
     */
    private function constructorForApi(string $type): CopyConstructorInterface
    {
        $constructors = [CrossSell::class, UpSell::class, Related::class, CatalogInventory::class];
        $extra = match ($type) {
            'bundle' => \Magento\Bundle\Model\Product\CopyConstructor\Bundle::class,
            'downloadable' => \Magento\Downloadable\Model\Product\CopyConstructor\Downloadable::class,
            'grouped' => \Magento\GroupedProduct\Model\Product\CopyConstructor\Grouped::class,
            default => null,
        };
        if ($extra !== null) {
            $constructors[] = $extra;
        }

        return $this->constructors->create(Composite::class, ['constructors' => $constructors]);
    }
}
