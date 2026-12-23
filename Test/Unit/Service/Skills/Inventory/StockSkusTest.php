<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Inventory;

use MagoAssistant\Mago\Service\Skills\Inventory\StockSkus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StockSkusTest extends TestCase
{
    #[Test]
    public function itReadsSkuAndSkusAsOneListWithoutBlanksOrRepeats(): void
    {
        $request = StockSkus::fromParams(['sku' => '24-MB01', 'skus' => [' 24-mb01 ', '', '24-MB04', '24-mb04', 'MH01']]);

        self::assertSame(['24-MB01', '24-MB04', 'MH01'], $request->skus);
        self::assertNull($request->findRefusal('stock_level'));
    }

    #[Test]
    public function itSkipsEntriesThatAreNoSku(): void
    {
        $request = StockSkus::fromParams(['skus' => ['24-MB01', ['24-MB04'], null, 1001]]);

        self::assertSame(['24-MB01', '1001'], $request->skus);
    }

    #[Test]
    public function itRefusesACallWithoutASku(): void
    {
        self::assertSame(
            'stock_level_msi needs skus, or sku for one product',
            StockSkus::fromParams(['skus' => ['', '  ']])->findRefusal('stock_level_msi')
        );
    }

    #[Test]
    public function itTakesUpToTheCapAndRefusesMore(): void
    {
        $atCap = StockSkus::fromParams(['skus' => $this->skus(StockSkus::MAX_SKUS)]);
        $overCap = StockSkus::fromParams(['skus' => $this->skus(StockSkus::MAX_SKUS + 1)]);

        self::assertNull($atCap->findRefusal('stock_level'));
        self::assertSame(
            'At most 50 SKUs per call, 51 were given. Split them over several calls.',
            $overCap->findRefusal('stock_level')
        );
    }

    /**
     * @return list<string>
     */
    private function skus(int $count): array
    {
        return array_map(static fn (int $i): string => 'SKU-' . $i, range(1, $count));
    }
}
