<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Inventory;

use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\StockInterface;
use MagoAssistant\Mago\Api\Tool\AdminDescribedToolInterface;
use MagoAssistant\Mago\Api\Tool\AvailabilityAwareToolInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Stock of products per MSI source and salable quantity per stock. Products, source items, sources
 * and stocks are each read once per call; the salable quantity is per SKU and stock.
 */
class StockLevelMsi implements AvailabilityAwareToolInterface, AdminDescribedToolInterface
{
    public function __construct(
        private readonly InventoryProducts $products,
        private readonly MsiStock $msiStock,
        private readonly MsiAvailability $msiAvailability,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->msiAvailability->isEnabled();
    }

    public function getName(): string
    {
        return 'stock_level_msi';
    }

    public function getAdminDescription(): string
    {
        return (string)__('Show the stock of products per source, and their salable quantity.');
    }

    public function getDescription(): string
    {
        return 'Show the stock of products by SKU: the physical quantity and in-stock status per '
            . 'inventory source, and the salable quantity per stock (physical quantity minus '
            . 'reservations for orders not yet shipped). Takes up to ' . StockSkus::MAX_SKUS . ' SKUs: '
            . 'for several products, pass them all in skus in one call instead of one call per product. '
            . 'Does not change stock and does not search products by name; the exact SKU is required.';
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
            'source_code' => [PiiClass::PUBLIC],
            'source_name' => [PiiClass::PUBLIC],
            'quantity' => [PiiClass::PUBLIC],
            'in_stock' => [PiiClass::PUBLIC],
            'stock_id' => [PiiClass::PUBLIC],
            'stock_name' => [PiiClass::PUBLIC],
            'salable_qty' => [PiiClass::PUBLIC],
            'is_salable' => [PiiClass::PUBLIC],
            'note' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'Present sources and stocks as short tables; for several products, one table with a row '
            . 'per product and source, and name the SKUs with found false: no product has them. Salable quantity can be '
            . 'lower than the physical quantity because of open order reservations; say so when they '
            . 'differ. A product without source rows, such as a configurable or bundle, has no stock of '
            . 'its own: suggest asking for the SKU of a child product.';
    }

    public function execute(array $params): array
    {
        $request = StockSkus::fromParams($params);
        $refusal = $request->findRefusal();
        if ($refusal !== null) {
            return $refusal->result();
        }
        if (!$this->isAvailable()) {
            return ['error' => 'Multi-Source Inventory is not enabled on this store'];
        }

        $products = $this->products->findBySkus($request->skus);
        $sourceItems = $this->msiStock->sourceItems(array_values(array_map(
            static fn (InventoryProduct $product): string => $product->sku,
            $products
        )));
        $sourceNames = $this->msiStock->sourceNames($this->sourceCodes($sourceItems));
        $stocks = $sourceItems === [] ? [] : $this->msiStock->stocks();

        $rows = [];
        foreach ($request->skus as $sku) {
            $product = $products[StockSkus::key($sku)] ?? null;
            if ($product === null) {
                $rows[] = StockSkus::notFoundRow($sku);
                continue;
            }

            $items = $sourceItems[StockSkus::key($product->sku)] ?? [];
            $rows[] = [
                'sku' => $product->sku,
                'product_name' => $product->name,
                'type' => $product->type,
                'sources' => array_map(
                    static fn (SourceItemInterface $item): array => self::sourceRow($item, $sourceNames),
                    $items
                ),
                'stocks' => $items === [] ? [] : $this->stockRows($product->sku, $stocks),
            ];
        }

        return ['products' => $rows];
    }

    /**
     * Physical quantity and status in one source
     *
     * @param array<string, string> $sourceNames
     * @return array<string, mixed>
     */
    private static function sourceRow(SourceItemInterface $item, array $sourceNames): array
    {
        $sourceCode = (string)$item->getSourceCode();

        return [
            'source_code' => $sourceCode,
            'source_name' => $sourceNames[$sourceCode] ?? $sourceCode,
            'quantity' => (float)$item->getQuantity(),
            'in_stock' => (bool)$item->getStatus(),
        ];
    }

    /**
     * @param array<string, list<SourceItemInterface>> $sourceItems
     * @return list<string>
     */
    private function sourceCodes(array $sourceItems): array
    {
        $codes = [];
        foreach ($sourceItems as $items) {
            foreach ($items as $item) {
                $codes[(string)$item->getSourceCode()] = true;
            }
        }

        return array_keys($codes);
    }

    /**
     * Salable quantity and status per stock
     *
     * @param string $sku
     * @param list<StockInterface> $stocks
     * @return list<array<string, mixed>>
     */
    private function stockRows(string $sku, array $stocks): array
    {
        $rows = [];
        foreach ($stocks as $stock) {
            $stockId = (int)$stock->getStockId();
            $row = [
                'stock_id' => $stockId,
                'stock_name' => (string)$stock->getName(),
            ];

            try {
                $row['salable_qty'] = $this->msiStock->salableQty($sku, $stockId);
                $row['is_salable'] = $this->msiStock->isSalable($sku, $stockId);
            } catch (\Throwable $e) {
                // Thrown for products without source item support and for stocks the SKU is not in:
                // Magento's own reason is the note, anything else is reported by reference.
                $row['note'] = $this->errorReporter->isMagentoReason($e)
                    ? $e->getMessage()
                    : $this->errorReporter->reportToolFailure('stock_level_msi', $e);
            }

            $rows[] = $row;
        }

        return $rows;
    }
}
