<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Inventory;

/**
 * A product a stock tool reports on, with its SKU as the catalog spells it
 */
final readonly class InventoryProduct
{
    public function __construct(
        public int $id,
        public string $sku,
        public string $name,
        public string $type
    ) {
    }
}
