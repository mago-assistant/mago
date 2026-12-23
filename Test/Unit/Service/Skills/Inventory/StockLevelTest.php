<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Inventory;

use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Model\Stock;
use MagoAssistant\Mago\Service\Skills\Inventory\InventoryProduct;
use MagoAssistant\Mago\Service\Skills\Inventory\MsiAvailability;
use MagoAssistant\Mago\Service\Skills\Inventory\StockLevel;
use MagoAssistant\Mago\Service\Skills\Inventory\StockSkus;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInventoryProducts;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLegacyStockItems;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeModuleManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StockLevelTest extends TestCase
{
    private FakeInventoryProducts $products;
    private FakeLegacyStockItems $stockItems;

    protected function setUp(): void
    {
        $this->products = new FakeInventoryProducts([
            new InventoryProduct(1, '24-MB01', 'Joust Duffle Bag', 'simple'),
            new InventoryProduct(2, '24-MB04', 'Strive Shoulder Pack', 'simple'),
        ]);
        $this->stockItems = new FakeLegacyStockItems([
            1 => $this->stockItem(100.0, true, true, Stock::BACKORDERS_NO),
            2 => $this->stockItem(0.0, false, true, Stock::BACKORDERS_YES_NOTIFY),
        ]);
    }

    #[Test]
    public function itAnswersSeveralSkusWithOneLookupEach(): void
    {
        $result = $this->tool()->execute(['skus' => ['24-MB01', '24-MB04']]);

        self::assertSame([
            'products' => [
                [
                    'sku' => '24-MB01',
                    'product_name' => 'Joust Duffle Bag',
                    'type' => 'simple',
                    'qty' => 100.0,
                    'is_in_stock' => true,
                    'manage_stock' => true,
                    'backorders' => 'no',
                    'notify_stock_qty' => 1.0,
                ],
                [
                    'sku' => '24-MB04',
                    'product_name' => 'Strive Shoulder Pack',
                    'type' => 'simple',
                    'qty' => 0.0,
                    'is_in_stock' => false,
                    'manage_stock' => true,
                    'backorders' => 'allowed_notify_customer',
                    'notify_stock_qty' => 1.0,
                ],
            ],
        ], $result);
        self::assertSame([['24-MB01', '24-MB04']], $this->products->calls);
        self::assertSame([[1, 2]], $this->stockItems->calls);
    }

    #[Test]
    public function itAnswersAnUnknownSkuInItsOwnRowAndTheOthersAsUsual(): void
    {
        $result = $this->tool()->execute(['skus' => ['24-MB01', 'NOPE-1', '24-MB04']]);

        self::assertArrayNotHasKey('error', $result);
        self::assertSame(['24-MB01', 'NOPE-1', '24-MB04'], array_column($result['products'], 'sku'));
        self::assertSame(['sku' => 'NOPE-1', 'error' => 'No product with SKU NOPE-1'], $result['products'][1]);
        self::assertSame(0.0, $result['products'][2]['qty']);
    }

    #[Test]
    public function itStillAnswersOneSkuGivenAsSku(): void
    {
        $result = $this->tool()->execute(['sku' => '24-mb01']);

        self::assertCount(1, $result['products']);
        self::assertSame('24-MB01', $result['products'][0]['sku']);
        self::assertSame(100.0, $result['products'][0]['qty']);
    }

    #[Test]
    public function itRefusesMoreSkusThanTheCapBeforeReadingTheCatalog(): void
    {
        $skus = array_map(static fn (int $i): string => 'SKU-' . $i, range(1, StockSkus::MAX_SKUS + 1));

        $result = $this->tool()->execute(['skus' => $skus]);

        self::assertSame(['error' => 'At most 50 SKUs per call, 51 were given. Split them over several calls.'], $result);
        self::assertSame([], $this->products->calls);
    }

    #[Test]
    public function itRefusesACallWithoutASku(): void
    {
        self::assertSame(['error' => 'stock_level needs skus, or sku for one product'], $this->tool()->execute([]));
    }

    private function tool(): StockLevel
    {
        return new StockLevel($this->products, $this->stockItems, new MsiAvailability(new FakeModuleManager()));
    }

    private function stockItem(float $qty, bool $isInStock, bool $manageStock, int $backorders): StockItemInterface
    {
        $item = $this->createStub(StockItemInterface::class);
        $item->method('getQty')->willReturn($qty);
        $item->method('getIsInStock')->willReturn($isInStock);
        $item->method('getManageStock')->willReturn($manageStock);
        $item->method('getBackorders')->willReturn($backorders);
        $item->method('getNotifyStockQty')->willReturn(1.0);

        return $item;
    }
}
