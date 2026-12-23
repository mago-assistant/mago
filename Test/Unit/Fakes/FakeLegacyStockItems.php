<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\CatalogInventory\Api\Data\StockItemInterface;
use MagoAssistant\Mago\Service\Skills\Inventory\LegacyStockItems;

/**
 * Answers with fixed stock items and records every lookup.
 */
class FakeLegacyStockItems extends LegacyStockItems
{
    /** @var list<list<int>> */
    public array $calls = [];

    /**
     * @param array<int, StockItemInterface> $itemsByProductId
     */
    public function __construct(private readonly array $itemsByProductId = [])
    {
    }

    public function forProducts(array $productIds): array
    {
        $this->calls[] = $productIds;

        return array_intersect_key($this->itemsByProductId, array_flip($productIds));
    }
}
