<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Service\Skills\Inventory\InventoryProduct;
use MagoAssistant\Mago\Service\Skills\Inventory\InventoryProducts;
use MagoAssistant\Mago\Service\Skills\Inventory\StockSkus;

/**
 * Finds products in a fixed catalog, case-insensitively like Magento, and records every lookup.
 */
class FakeInventoryProducts extends InventoryProducts
{
    /** @var list<list<string>> */
    public array $calls = [];

    /**
     * @param list<InventoryProduct> $catalog
     */
    public function __construct(private readonly array $catalog = [])
    {
    }

    public function findBySkus(array $skus): array
    {
        $this->calls[] = $skus;
        $wanted = array_map(StockSkus::key(...), $skus);

        $found = [];
        foreach ($this->catalog as $product) {
            if (in_array(StockSkus::key($product->sku), $wanted, true)) {
                $found[StockSkus::key($product->sku)] = $product;
            }
        }

        return $found;
    }
}
