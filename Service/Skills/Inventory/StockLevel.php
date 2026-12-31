<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Inventory;

use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Model\Stock;
use MagoAssistant\Mago\Api\Tool\AdminDescribedToolInterface;
use MagoAssistant\Mago\Api\Tool\AvailabilityAwareToolInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Stock of products from the legacy catalog stock item. Only offered without MSI, where that
 * item is the single source of truth; with MSI it holds the default source only.
 */
class StockLevel implements AvailabilityAwareToolInterface, AdminDescribedToolInterface
{
    private const BACKORDERS = [
        Stock::BACKORDERS_NO => 'no',
        Stock::BACKORDERS_YES_NONOTIFY => 'allowed',
        Stock::BACKORDERS_YES_NOTIFY => 'allowed_notify_customer',
    ];

    public function __construct(
        private readonly InventoryProducts $products,
        private readonly LegacyStockItems $stockItems,
        private readonly MsiAvailability $msiAvailability
    ) {
    }

    public function isAvailable(): bool
    {
        return !$this->msiAvailability->isEnabled();
    }

    public function getName(): string
    {
        return 'stock_level';
    }

    public function getAdminDescription(): string
    {
        return (string)__('Show the stock of products.');
    }

    public function getDescription(): string
    {
        return 'Show the stock of products by SKU from the single catalog stock item: quantity, '
            . 'in-stock status, whether stock is managed and whether backorders are allowed. Takes up to '
            . StockSkus::MAX_SKUS . ' SKUs: for several products, pass them all in skus in one call '
            . 'instead of one call per product. Does not know inventory sources, warehouses or '
            . 'reservations, does not change stock and does not search products by name; the exact SKU '
            . 'is required.';
    }

    public function getParameterSchema(): array
    {
        return StockSkus::parameterSchema();
    }

    public function getMagentoAcl(array $input = []): string
    {
        return 'Magento_Catalog::products';
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function isReadOnlyAction(array $input): bool
    {
        return true;
    }

    public function getFieldClassification(string $action = ''): array
    {
        return [
            'sku' => [PiiClass::PUBLIC],
            'found' => [PiiClass::PUBLIC],
            'product_name' => [PiiClass::PUBLIC],
            'type' => [PiiClass::PUBLIC],
            'qty' => [PiiClass::PUBLIC],
            'is_in_stock' => [PiiClass::PUBLIC],
            'manage_stock' => [PiiClass::PUBLIC],
            'backorders' => [PiiClass::PUBLIC],
            'notify_stock_qty' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'When manage_stock is false the quantity is not tracked and the product is always '
            . 'orderable; say that instead of reporting the number. A configurable or bundle product '
            . 'has no quantity of its own: suggest asking for the SKU of a child product. Show several '
            . 'products as one table, one row per product, and name the SKUs with found false: no product has them.';
    }

    public function execute(array $params): array
    {
        $request = StockSkus::fromParams($params);
        $refusal = $request->findRefusal();
        if ($refusal !== null) {
            return $refusal->result();
        }

        $products = $this->products->findBySkus($request->skus);
        $stockItems = $this->stockItems->forProducts(array_values(array_map(
            static fn (InventoryProduct $product): int => $product->id,
            $products
        )));

        $rows = [];
        foreach ($request->skus as $sku) {
            $product = $products[StockSkus::key($sku)] ?? null;
            $rows[] = $product === null
                ? StockSkus::notFoundRow($sku)
                : $this->row($product, $stockItems[$product->id]);
        }

        return ['products' => $rows];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(InventoryProduct $product, StockItemInterface $item): array
    {
        return [
            'sku' => $product->sku,
            'product_name' => $product->name,
            'type' => $product->type,
            'qty' => (float)$item->getQty(),
            'is_in_stock' => (bool)$item->getIsInStock(),
            'manage_stock' => (bool)$item->getManageStock(),
            'backorders' => self::BACKORDERS[(int)$item->getBackorders()] ?? 'no',
            'notify_stock_qty' => (float)$item->getNotifyStockQty(),
        ];
    }
}
