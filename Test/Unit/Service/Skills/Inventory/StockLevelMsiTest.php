<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Inventory;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\StockInterface;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Skills\Inventory\InventoryProduct;
use MagoAssistant\Mago\Service\Skills\Inventory\MsiAvailability;
use MagoAssistant\Mago\Service\Skills\Inventory\StockLevelMsi;
use MagoAssistant\Mago\Service\Skills\Inventory\StockSkus;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInventoryProducts;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeModuleManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeMsiStock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StockLevelMsiTest extends TestCase
{
    private FakeInventoryProducts $products;

    protected function setUp(): void
    {
        $this->products = new FakeInventoryProducts([
            new InventoryProduct(1, '24-MB01', 'Joust Duffle Bag', 'simple'),
            new InventoryProduct(2, '24-MB04', 'Strive Shoulder Pack', 'simple'),
            new InventoryProduct(3, 'MH01', 'Chaz Kangeroo Hoodie', 'configurable'),
        ]);
    }

    #[Test]
    public function itAnswersSeveralSkusWithOneReadOfSourceItemsSourcesAndStocks(): void
    {
        $msiStock = $this->msiStock(['24-MB01|1' => 8.0, '24-MB04|1' => 0.0]);

        $result = $this->tool($msiStock)->execute(['skus' => ['24-MB01', '24-MB04']]);

        self::assertSame([
            [
                'sku' => '24-MB01',
                'product_name' => 'Joust Duffle Bag',
                'type' => 'simple',
                'sources' => [
                    ['source_code' => 'default', 'source_name' => 'Default Source', 'quantity' => 10.0, 'in_stock' => true],
                    ['source_code' => 'eu', 'source_name' => 'EU Warehouse', 'quantity' => 2.0, 'in_stock' => false],
                ],
                'stocks' => [
                    ['stock_id' => 1, 'stock_name' => 'Default Stock', 'salable_qty' => 8.0, 'is_salable' => true],
                ],
            ],
            [
                'sku' => '24-MB04',
                'product_name' => 'Strive Shoulder Pack',
                'type' => 'simple',
                'sources' => [
                    ['source_code' => 'default', 'source_name' => 'Default Source', 'quantity' => 0.0, 'in_stock' => false],
                ],
                'stocks' => [
                    ['stock_id' => 1, 'stock_name' => 'Default Stock', 'salable_qty' => 0.0, 'is_salable' => false],
                ],
            ],
        ], $result['products']);
        self::assertSame([['24-MB01', '24-MB04']], $this->products->calls);
        self::assertSame(['sourceItems', 'sourceNames', 'stocks'], $msiStock->calledMethods());
        self::assertSame(['sourceNames', ['default', 'eu']], $msiStock->calls[1]);
    }

    #[Test]
    public function itAnswersAnUnknownSkuInItsOwnRowAndTheOthersAsUsual(): void
    {
        $result = $this->tool($this->msiStock())->execute(['skus' => ['NOPE-1', '24-MB01']]);

        self::assertArrayNotHasKey('error', $result);
        self::assertSame(['sku' => 'NOPE-1', 'error' => 'No product with SKU NOPE-1'], $result['products'][0]);
        self::assertSame('24-MB01', $result['products'][1]['sku']);
        self::assertCount(2, $result['products'][1]['sources']);
    }

    #[Test]
    public function itGivesAProductWithoutSourceItemsNoStocks(): void
    {
        $msiStock = $this->msiStock();

        $result = $this->tool($msiStock)->execute(['sku' => 'mh01']);

        self::assertSame(
            [['sku' => 'MH01', 'product_name' => 'Chaz Kangeroo Hoodie', 'type' => 'configurable', 'sources' => [], 'stocks' => []]],
            $result['products']
        );
        self::assertNotContains('stocks', $msiStock->calledMethods());
    }

    #[Test]
    public function itNotesMagentosReasonWhenTheSalableQuantityCannotBeRead(): void
    {
        $msiStock = $this->msiStock(['24-MB01|1' => new LocalizedException(__('The SKU is not assigned to the stock.'))]);

        $result = $this->tool($msiStock)->execute(['skus' => ['24-MB01']]);

        self::assertSame(
            [['stock_id' => 1, 'stock_name' => 'Default Stock', 'note' => 'The SKU is not assigned to the stock.']],
            $result['products'][0]['stocks']
        );
    }

    #[Test]
    public function itRefusesMoreSkusThanTheCapBeforeReadingTheCatalog(): void
    {
        $skus = array_map(static fn (int $i): string => 'SKU-' . $i, range(1, StockSkus::MAX_SKUS + 1));
        $msiStock = $this->msiStock();

        $result = $this->tool($msiStock)->execute(['skus' => $skus]);

        self::assertSame(['error' => 'At most 50 SKUs per call, 51 were given. Split them over several calls.'], $result);
        self::assertSame([], $this->products->calls);
        self::assertSame([], $msiStock->calls);
    }

    #[Test]
    public function itRefusesWhenMultiSourceInventoryIsOff(): void
    {
        $tool = new StockLevelMsi(
            $this->products,
            $this->msiStock(),
            new MsiAvailability(new FakeModuleManager()),
            $this->errorReporter()
        );

        self::assertSame(
            ['error' => 'Multi-Source Inventory is not enabled on this store'],
            $tool->execute(['skus' => ['24-MB01']])
        );
    }

    /**
     * @param array<string, float|\Throwable> $salableQty
     */
    private function msiStock(array $salableQty = []): FakeMsiStock
    {
        return new FakeMsiStock(
            [
                $this->sourceItem('24-MB01', 'default', 10.0, true),
                $this->sourceItem('24-MB01', 'eu', 2.0, false),
                $this->sourceItem('24-MB04', 'default', 0.0, false),
            ],
            ['default' => 'Default Source', 'eu' => 'EU Warehouse'],
            [$this->stock(1, 'Default Stock')],
            $salableQty
        );
    }

    private function tool(FakeMsiStock $msiStock): StockLevelMsi
    {
        $moduleManager = new FakeModuleManager();
        foreach (['Magento_Inventory', 'Magento_InventoryApi', 'Magento_InventorySales', 'Magento_InventorySalesApi'] as $module) {
            $moduleManager->withEnabledModule($module);
        }

        return new StockLevelMsi($this->products, $msiStock, new MsiAvailability($moduleManager), $this->errorReporter());
    }

    private function errorReporter(): ErrorReporter
    {
        return new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic());
    }

    private function sourceItem(string $sku, string $sourceCode, float $quantity, bool $inStock): SourceItemInterface
    {
        $item = $this->createStub(SourceItemInterface::class);
        $item->method('getSku')->willReturn($sku);
        $item->method('getSourceCode')->willReturn($sourceCode);
        $item->method('getQuantity')->willReturn($quantity);
        $item->method('getStatus')->willReturn((int)$inStock);

        return $item;
    }

    private function stock(int $stockId, string $name): StockInterface
    {
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn($stockId);
        $stock->method('getName')->willReturn($name);

        return $stock;
    }
}
