<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Catalog;

use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\StoreValues;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Store view values in the real attribute tables: found per store view, and removed for one product
 */
final class StoreValuesTest extends TestCase
{
    private const ATTRIBUTE = 'meta_keyword';

    private int $productId = 0;
    private int $storeId = 0;

    protected function setUp(): void
    {
        $resource = MagentoObjectManager::get()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $this->productId = (int)$connection->fetchOne(
            $connection->select()->from($resource->getTableName('catalog_product_entity'), ['entity_id'])->where('type_id = ?', 'simple')->order('entity_id ASC')->limit(1)
        );
        $store = $this->storeId = (int)$connection->fetchOne($connection->select()->from($resource->getTableName('store'), ['store_id'])->where('store_id > 0')->limit(1));
        if ($this->productId === 0 || $store === 0) {
            self::markTestSkipped('The shop needs a product and a store view.');
        }
        MagentoObjectManager::get()->get(ProductAction::class)->updateAttributes([$this->productId], [self::ATTRIBUTE => 'Mago store value test'], $store);
    }

    protected function tearDown(): void
    {
        MagentoObjectManager::get()->create(StoreValues::class)->clear($this->productId, [self::ATTRIBUTE]);
    }

    #[Test]
    public function itCountsAStoreViewValueAndRemovesIt(): void
    {
        $storeValues = MagentoObjectManager::get()->create(StoreValues::class);

        $before = $storeValues->overrides([$this->productId], [self::ATTRIBUTE, 'url_key', 'sku']);
        $cleared = $storeValues->clear($this->productId, [self::ATTRIBUTE]);
        $after = $storeValues->overrides([$this->productId], [self::ATTRIBUTE]);

        $ours = array_values(array_filter($cleared, fn (array $value): bool => $value['store_id'] === $this->storeId));
        self::assertSame([self::ATTRIBUTE], array_values(array_unique(array_column($before, 'attribute'))), 'url_key and sku are never counted');
        self::assertCount(1, $ours);
        self::assertSame('Mago store value test', $ours[0]['value']);
        self::assertMatchesRegularExpression('/\(.+\)$/', $ours[0]['store_view']);
        self::assertContains(['store_view' => $ours[0]['store_view'], 'attribute' => self::ATTRIBUTE, 'products' => 1], $before);
        self::assertSame([], $after);
    }
}
