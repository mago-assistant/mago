<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Skills\Catalog;

use Magento\Catalog\Api\Data\ProductLinkExtensionFactory;
use Magento\Catalog\Api\Data\ProductLinkInterface;
use Magento\Catalog\Api\ProductLinkRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\DuplicateProductAction;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Exercise the real product copier, including link loading and URL rewrites between copies.
 * All products in the test are temporary and have no media files.
 */
final class DuplicateProductTest extends TestCase
{
    #[Test]
    public function aCustomCopyAndAPlainCopyKeepTheOriginalRelationsAndLeaveTheSourceAlone(): void
    {
        $om = MagentoObjectManager::get();
        $resource = $om->get(ProductResource::class);
        $products = $om->get(ProductRepositoryInterface::class);
        $sku = 'mago-copy-' . bin2hex(random_bytes(5));
        $resource->beginTransaction();
        try {
            $linked = $this->createProduct($sku . '-related');
            $source = $this->createProduct($sku);
            $link = $om->create(ProductLinkInterface::class);
            $link->setSku($sku)->setLinkedProductSku($linked->getSku())->setLinkType('related')->setPosition(3);
            $option = $om->create(Option::class);
            $option->setProductSku($sku);
            $option->setTitle('Gift note')->setType('field')->setPriceType('fixed')->setPrice(2)->setIsRequire(false);
            $source->setOptions([$option]);
            $source->setCanSaveCustomOptions(true);
            $resource->save($source);
            $om->get(ProductLinkRepositoryInterface::class)->save($link);

            $action = $om->get(DuplicateProductAction::class);
            $taken = $action->findRefusal(['source_sku' => $sku, 'copies' => [[], ['url_key' => $sku]]]);
            self::assertStringContainsString('already in use', $taken['error']);
            $params = ['source_sku' => $sku, 'copies' => [[
                'sku' => $sku . '-new', 'url_key' => $sku . '-custom', 'name' => 'Blue shirt',
                'price' => 14.95, 'status' => 'enabled', 'attributes' => ['description' => 'Blue cotton'],
            ], []]];
            self::assertNull($action->findRefusal($params));
            $result = $action->execute($params, 7);
            self::assertArrayNotHasKey('error', $result, $result['error'] ?? '');
            self::assertCount(2, $result['copies']);
            self::assertCount(2, $result['_links']);
            [$first, $second] = $result['copies'];

            $custom = $products->getById($first['id'], true, 0, true);
            self::assertSame($sku . '-new', $custom->getSku());
            self::assertSame($sku . '-custom', $custom->getUrlKey());
            self::assertSame('Blue shirt', $custom->getName());
            self::assertSame('Blue cotton', $custom->getDescription());
            self::assertSame(14.95, (float)$custom->getPrice());
            self::assertSame(Status::STATUS_ENABLED, (int)$custom->getStatus());

            $plain = $products->getById($second['id'], true, 0, true);
            self::assertNotSame($sku, $plain->getSku());
            self::assertNotSame($sku, $plain->getUrlKey());
            self::assertSame(Status::STATUS_DISABLED, (int)$plain->getStatus());
            $original = $products->get($sku, true, 0, true);
            self::assertSame(Status::STATUS_ENABLED, (int)$original->getStatus());
            self::assertNotEmpty($original->getCategoryIds());
            self::assertNotEmpty($original->getWebsiteIds());
            foreach ([$original, $plain] as $product) {
                self::assertSame('Shirt', $product->getName());
                self::assertSame('Cotton', $product->getDescription());
                self::assertSame(10.0, (float)$product->getPrice());
            }
            foreach ([$original, $plain, $custom] as $product) {
                self::assertSame($source->getAttributeSetId(), $product->getAttributeSetId());
                self::assertSame($original->getCategoryIds(), $product->getCategoryIds());
                self::assertSame($original->getWebsiteIds(), $product->getWebsiteIds());
                self::assertSame('Gift note', array_values($product->getOptions())[0]->getTitle());
                self::assertSame($linked->getSku(), $product->getProductLinks()[0]->getLinkedProductSku());
                self::assertSame(3, (int)$product->getProductLinks()[0]->getPosition());
            }
        } finally {
            $resource->rollBack();
        }
    }

    #[Test]
    public function groupedChildrenKeepTheirQuantityAndGeneratedSkusRespectExplicitOnes(): void
    {
        $om = MagentoObjectManager::get();
        if (!$om->get(Manager::class)->isEnabled('Magento_GroupedProduct')) {
            self::markTestSkipped('Needs grouped products');
        }
        $resource = $om->get(ProductResource::class);
        $sku = 'mago-copy-' . bin2hex(random_bytes(5)) . '-group';
        $resource->beginTransaction();
        try {
            $child = $this->createProduct($sku . '-child');
            $this->createProduct($sku, 'grouped');
            $link = $om->create(ProductLinkInterface::class);
            $link->setSku($sku)->setLinkedProductSku($child->getSku())->setLinkType('associated')->setPosition(1);
            $link->setExtensionAttributes($om->get(ProductLinkExtensionFactory::class)->create()->setQty(2));
            $om->get(ProductLinkRepositoryInterface::class)->save($link);

            $result = $om->get(DuplicateProductAction::class)->execute([
                'source_sku' => $sku, 'copies' => [[], ['sku' => $sku . '-1', 'url_key' => $sku . '-1']],
            ], 7);
            self::assertArrayNotHasKey('error', $result, $result['error'] ?? '');
            self::assertSame($sku . '-1', $result['copies'][1]['sku']);
            self::assertNotSame($sku . '-1', $result['copies'][0]['sku']);
            foreach ($result['copies'] as $copy) {
                $product = $om->get(ProductRepositoryInterface::class)->getById($copy['id'], true, 0, true);
                $links = $product->getProductLinks();
                self::assertCount(1, $links);
                self::assertSame('associated', $links[0]->getLinkType());
                self::assertSame($child->getSku(), $links[0]->getLinkedProductSku());
                self::assertSame(2.0, (float)$links[0]->getExtensionAttributes()->getQty());
            }
        } finally {
            $resource->rollBack();
        }
    }

    private function createProduct(string $sku, string $type = 'simple'): Product
    {
        $om = MagentoObjectManager::get();
        $store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
        $product = $om->create(Product::class);
        $product->setStoreId(0)->setTypeId($type)->setAttributeSetId($product->getDefaultAttributeSetId());
        $product->setWebsiteIds([$store->getWebsiteId()])->setCategoryIds([$store->getRootCategoryId()]);
        $product->setSku($sku)->setUrlKey($sku)->setName('Shirt')->setDescription('Cotton')->setPrice(10);
        $product->setStatus(Status::STATUS_ENABLED)->setVisibility(4)->setWeight(1);
        $om->get(ProductResource::class)->save($product);
        return $product;
    }
}
