<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Framework\DB\Select;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;

/**
 * Turns a selection into product ids with Magento's product collection, so attribute filters see
 * the value of the chosen store scope. Stock uses the default stock, which Magento keeps up to date
 * with and without Multi-Source Inventory.
 */
class ProductSelector implements ProductSelectorInterface
{
    private const DEFAULT_STOCK_ID = 1;
    private const ALL_WEBSITES = 0;
    private const SECONDS_PER_DAY = 86400;

    /**
     * Columns of the product table itself, which are no EAV attributes but can be filtered on
     */
    private const STATIC_FIELDS = ['entity_id', 'sku', 'type_id', 'attribute_set_id', 'created_at', 'updated_at'];

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly ResourceConnection $resourceConnection,
        private readonly AttributeCatalogInterface $attributes
    ) {
    }

    /**
     * The first products of the selection by id. Always the same ones for the same selection:
     * Magento's getAllIds() drops the order, so with a limit MySQL picks any of them, and a run that
     * compares with an earlier one would see products come and go that never changed.
     */
    public function select(ProductSelection $selection, int $storeId, int $limit): array
    {
        $collection = $this->collection($selection, $storeId);
        $select = (clone $collection->getSelect())
            ->reset(Select::ORDER)
            ->reset(Select::LIMIT_COUNT)
            ->reset(Select::LIMIT_OFFSET)
            ->reset(Select::COLUMNS)
            ->columns('e.entity_id')
            ->distinct(true)
            ->order('e.entity_id ASC')
            ->limit($limit);

        return array_values(array_map('intval', $collection->getConnection()->fetchCol($select)));
    }

    public function count(ProductSelection $selection, int $storeId): int
    {
        return $this->collection($selection, $storeId)->getSize();
    }

    /**
     * @throws BulkUpdateException
     */
    private function collection(ProductSelection $selection, int $storeId): Collection
    {
        $collection = $this->collectionFactory->create();
        $collection->setStoreId($storeId);

        if ($selection->skus !== []) {
            $collection->addFieldToFilter('sku', ['in' => $selection->skus]);
        }
        if ($selection->categoryIds !== []) {
            $collection->addCategoriesFilter(['in' => $selection->categoryIds]);
        }
        foreach ($selection->attributeFilters as $filter) {
            $collection->addAttributeToFilter($filter->attributeCode, $this->condition($filter));
        }
        $this->filterStock($collection, $selection);
        if ($selection->topSellers !== null) {
            $collection->addIdFilter($this->topSellerIds($selection->topSellers) ?: [0]);
        }

        return $collection;
    }

    /**
     * @return array<string, mixed>
     * @throws BulkUpdateException
     */
    private function condition(AttributeFilter $filter): array
    {
        $value = in_array($filter->attributeCode, self::STATIC_FIELDS, true)
            ? $filter->value
            : $this->optionValue($this->attribute($filter->attributeCode), $filter->value);

        return match ($filter->operator) {
            'null' => ['null' => true],
            'notnull' => ['notnull' => true],
            'like' => ['like' => $this->likePattern($value)],
            default => [$filter->operator => $value],
        };
    }

    /**
     * @param string|list<string>|null $value
     */
    private function likePattern(string|array|null $value): string
    {
        $text = is_string($value) ? $value : '';

        return str_contains($text, '%') ? $text : '%' . $text . '%';
    }

    /**
     * @throws BulkUpdateException
     */
    private function attribute(string $code): AttributeInfo
    {
        return $this->attributes->find($code)
            ?? throw BulkUpdateException::because(sprintf('There is no product attribute "%s".', $code));
    }

    /**
     * An option attribute is filtered on option ids; the model may name the option by its label.
     *
     * @param string|list<string>|null $value
     * @return string|list<string>|null
     */
    private function optionValue(AttributeInfo $attribute, string|array|null $value): string|array|null
    {
        if ($attribute->options === [] || $value === null) {
            return $value;
        }
        $toId = static fn (string $option): string => $attribute->options[mb_strtolower(trim($option))] ?? $option;

        return is_array($value) ? array_map($toId, $value) : $toId($value);
    }

    private function filterStock(Collection $collection, ProductSelection $selection): void
    {
        if ($selection->stockStatus !== null) {
            $collection->getSelect()->join(
                ['mago_stock_status' => $this->resourceConnection->getTableName('cataloginventory_stock_status')],
                'mago_stock_status.product_id = e.entity_id AND mago_stock_status.website_id = ' . self::ALL_WEBSITES
                . ' AND mago_stock_status.stock_id = ' . self::DEFAULT_STOCK_ID,
                []
            )->where('mago_stock_status.stock_status = ?', $selection->stockStatus === ProductSelection::STOCK_IN ? 1 : 0);
        }
        if ($selection->maxQty !== null) {
            $collection->getSelect()->join(
                ['mago_stock_item' => $this->resourceConnection->getTableName('cataloginventory_stock_item')],
                'mago_stock_item.product_id = e.entity_id AND mago_stock_item.stock_id = ' . self::DEFAULT_STOCK_ID,
                []
            )->where('mago_stock_item.qty <= ?', (string)$selection->maxQty);
        }
    }

    /**
     * @return list<int>
     */
    private function topSellerIds(TopSellers $topSellers): array
    {
        $connection = $this->resourceConnection->getConnection();
        $metric = $topSellers->metric === TopSellers::METRIC_REVENUE ? 'SUM(oi.base_row_total)' : 'SUM(oi.qty_ordered)';
        $select = $connection->select()
            ->from(['oi' => $this->resourceConnection->getTableName('sales_order_item')], ['oi.product_id'])
            ->join(['o' => $this->resourceConnection->getTableName('sales_order')], 'o.entity_id = oi.order_id', [])
            ->where('o.created_at >= ?', gmdate('Y-m-d H:i:s', time() - $topSellers->days * self::SECONDS_PER_DAY))
            ->where('o.state NOT IN (?)', ['canceled', 'closed'])
            ->where('oi.parent_item_id IS NULL')
            ->where('oi.product_id IS NOT NULL')
            ->group('oi.product_id')
            ->order([new Expression($metric . ' DESC'), 'oi.product_id ASC'])
            ->limit($topSellers->limit);

        return array_values(array_map('intval', $connection->fetchCol($select)));
    }
}
