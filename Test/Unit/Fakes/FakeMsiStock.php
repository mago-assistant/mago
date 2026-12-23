<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\StockInterface;
use MagoAssistant\Mago\Service\Skills\Inventory\MsiStock;
use MagoAssistant\Mago\Service\Skills\Inventory\StockSkus;

/**
 * Answers MSI reads from fixed data and records every call. A salable quantity given as a Throwable
 * is thrown, the way Magento's MSI services throw for a SKU a stock does not hold.
 */
class FakeMsiStock extends MsiStock
{
    /** @var list<array{0: string, 1?: mixed}> */
    public array $calls = [];

    /**
     * @param list<SourceItemInterface> $sourceItems
     * @param array<string, string> $sourceNames
     * @param list<StockInterface> $stocks
     * @param array<string, float|\Throwable> $salableQty Keyed by "<sku>|<stock id>"
     */
    public function __construct(
        private readonly array $sourceItems = [],
        private readonly array $sourceNames = [],
        private readonly array $stocks = [],
        private readonly array $salableQty = []
    ) {
    }

    public function sourceItems(array $skus): array
    {
        $this->calls[] = ['sourceItems', $skus];
        $wanted = array_map(StockSkus::key(...), $skus);

        $bySku = [];
        foreach ($this->sourceItems as $item) {
            if (in_array(StockSkus::key((string)$item->getSku()), $wanted, true)) {
                $bySku[StockSkus::key((string)$item->getSku())][] = $item;
            }
        }

        return $bySku;
    }

    public function sourceNames(array $sourceCodes): array
    {
        $this->calls[] = ['sourceNames', $sourceCodes];

        return array_intersect_key($this->sourceNames, array_flip($sourceCodes));
    }

    public function stocks(): array
    {
        $this->calls[] = ['stocks'];

        return $this->stocks;
    }

    public function salableQty(string $sku, int $stockId): float
    {
        $qty = $this->salableQty[$sku . '|' . $stockId] ?? 0.0;
        if ($qty instanceof \Throwable) {
            throw $qty;
        }

        return $qty;
    }

    public function isSalable(string $sku, int $stockId): bool
    {
        return $this->salableQty($sku, $stockId) > 0;
    }

    /**
     * @return list<string>
     */
    public function calledMethods(): array
    {
        return array_column($this->calls, 0);
    }
}
