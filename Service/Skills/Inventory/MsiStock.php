<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Inventory;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventoryApi\Api\Data\SourceInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryApi\Api\SourceItemRepositoryInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\InventoryApi\Api\StockRepositoryInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;

/**
 * The Multi-Source Inventory reads of stock_level_msi. The MSI services are resolved when a method
 * runs rather than injected, because stores can disable or remove the Inventory modules and a
 * constructor dependency on them would then break the whole tool registry.
 */
class MsiStock
{
    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
    }

    /**
     * The source items of all given SKUs in one query
     *
     * @param list<string> $skus
     * @return array<string, list<SourceItemInterface>> Keyed by StockSkus::key() of the SKU
     */
    public function sourceItems(array $skus): array
    {
        if ($skus === []) {
            return [];
        }

        /** @var SourceItemRepositoryInterface $repository */
        $repository = $this->objectManager->get(SourceItemRepositoryInterface::class);
        $criteria = $this->searchCriteriaBuilder->addFilter(SourceItemInterface::SKU, $skus, 'in')->create();

        $bySku = [];
        foreach ($repository->getList($criteria)->getItems() as $item) {
            $bySku[StockSkus::key((string)$item->getSku())][] = $item;
        }

        return $bySku;
    }

    /**
     * @param list<string> $sourceCodes
     * @return array<string, string> Source name by source code
     */
    public function sourceNames(array $sourceCodes): array
    {
        if ($sourceCodes === []) {
            return [];
        }

        /** @var SourceRepositoryInterface $repository */
        $repository = $this->objectManager->get(SourceRepositoryInterface::class);
        $criteria = $this->searchCriteriaBuilder->addFilter(SourceInterface::SOURCE_CODE, $sourceCodes, 'in')->create();

        $names = [];
        foreach ($repository->getList($criteria)->getItems() as $source) {
            $names[(string)$source->getSourceCode()] = (string)$source->getName();
        }

        return $names;
    }

    /**
     * @return list<StockInterface>
     */
    public function stocks(): array
    {
        /** @var StockRepositoryInterface $repository */
        $repository = $this->objectManager->get(StockRepositoryInterface::class);

        return array_values($repository->getList($this->searchCriteriaBuilder->create())->getItems());
    }

    public function salableQty(string $sku, int $stockId): float
    {
        /** @var GetProductSalableQtyInterface $getProductSalableQty */
        $getProductSalableQty = $this->objectManager->get(GetProductSalableQtyInterface::class);

        return (float)$getProductSalableQty->execute($sku, $stockId);
    }

    public function isSalable(string $sku, int $stockId): bool
    {
        /** @var IsProductSalableInterface $isProductSalable */
        $isProductSalable = $this->objectManager->get(IsProductSalableInterface::class);

        return $isProductSalable->execute($sku, $stockId);
    }
}
