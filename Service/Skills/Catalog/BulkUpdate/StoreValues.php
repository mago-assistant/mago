<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Service\Catalog\CatalogEntityLink;

/**
 * Reads and removes store view values straight in the attribute tables. URL keys are left alone:
 * their store values drive the store's URL rewrites, which only Magento's own save keeps right.
 */
class StoreValues implements StoreValuesInterface
{
    private const NEVER_CLEARED = ['url_key', 'url_path'];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly EavConfig $eavConfig,
        private readonly CatalogEntityLink $entityLink,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function overrides(array $productIds, array $attributeCodes): array
    {
        $attributes = $this->storeScopedAttributes($attributeCodes);
        if ($productIds === [] || $attributes === []) {
            return [];
        }

        $storeNames = $this->storeNames();
        $rows = [];
        foreach ($this->byTable($attributes) as $table => $tableAttributes) {
            $select = $this->valuesSelect($table, array_keys($tableAttributes))
                ->reset(Select::COLUMNS)
                ->columns(['store_id' => 'value.store_id', 'attribute_id' => 'value.attribute_id', 'products' => 'COUNT(DISTINCT product.entity_id)'])
                ->where('product.entity_id IN (?)', $productIds)
                ->group(['value.store_id', 'value.attribute_id']);
            foreach ($this->resourceConnection->getConnection()->fetchAll($select) as $row) {
                $rows[] = [
                    'store_view' => $storeNames[(int)$row['store_id']] ?? (string)$row['store_id'],
                    'attribute' => $tableAttributes[(int)$row['attribute_id']],
                    'products' => (int)$row['products'],
                ];
            }
        }

        return $rows;
    }

    public function clear(int $productId, array $attributeCodes, ?int $storeId = null): array
    {
        $connection = $this->resourceConnection->getConnection();
        $found = $this->ownValues($productId, $attributeCodes, $storeId);
        foreach ($found as $table => $rows) {
            $connection->delete($table, ['value_id IN (?)' => array_column($rows, 'value_id')]);
        }

        return $this->described($found);
    }

    public function valuesOf(int $productId, array $attributeCodes): array
    {
        return $this->described($this->ownValues($productId, $attributeCodes, null));
    }

    /**
     * @param array<string, list<array<string, mixed>>> $found per table
     * @return list<array{attribute: string, store_id: int, store_view: string, value: ?string}>
     */
    private function described(array $found): array
    {
        $storeNames = $this->storeNames();

        return array_values(array_merge([], ...array_map(
            static fn (array $rows): array => array_map(
                static fn (array $row): array => [
                    'attribute' => (string)$row['attribute'],
                    'store_id' => (int)$row['store_id'],
                    'store_view' => $storeNames[(int)$row['store_id']] ?? (string)$row['store_id'],
                    'value' => $row['value'] === null ? null : (string)$row['value'],
                ],
                $rows
            ),
            array_values($found)
        )));
    }

    public function ownValueCodes(int $productId, array $attributeCodes, int $storeId): array
    {
        $codes = [];
        foreach ($this->ownValues($productId, $attributeCodes, $storeId) as $rows) {
            $codes = array_merge($codes, array_column($rows, 'attribute'));
        }

        return array_values(array_unique($codes));
    }

    /**
     * @param list<string> $attributeCodes
     * @return array<string, list<array<string, mixed>>> per table: value_id, attribute, store_id, value
     */
    private function ownValues(int $productId, array $attributeCodes, ?int $storeId): array
    {
        $found = [];
        foreach ($this->byTable($this->storeScopedAttributes($attributeCodes)) as $table => $tableAttributes) {
            $select = $this->valuesSelect($table, array_keys($tableAttributes))
                ->reset(Select::COLUMNS)
                ->columns(['value_id' => 'value.value_id', 'attribute_id' => 'value.attribute_id', 'store_id' => 'value.store_id', 'value' => 'value.value'])
                ->where('product.entity_id = ?', $productId);
            if ($storeId !== null) {
                $select->where('value.store_id = ?', $storeId);
            }
            $rows = $this->resourceConnection->getConnection()->fetchAll($select);
            if ($rows !== []) {
                $found[$table] = array_values(array_map(
                    static fn (array $row): array => ['attribute' => $tableAttributes[(int)$row['attribute_id']]] + $row,
                    $rows
                ));
            }
        }

        return $found;
    }

    /**
     * @param list<int> $attributeIds
     */
    private function valuesSelect(string $table, array $attributeIds): Select
    {
        $linkField = $this->entityLink->field(ProductInterface::class);
        $select = $this->resourceConnection->getConnection()->select()
            ->from(['value' => $table], [])
            ->join(
                ['product' => $this->resourceConnection->getTableName('catalog_product_entity')],
                sprintf('product.%1$s = value.%1$s', $linkField),
                []
            )
            ->where('value.store_id <> 0')
            ->where('value.attribute_id IN (?)', $attributeIds);
        $this->entityLink->onlyCurrentVersion($select, 'product', ProductInterface::class);

        return $select;
    }

    /**
     * @param list<string> $attributeCodes
     * @return list<Attribute> Attributes that can have a value per store view or website
     */
    private function storeScopedAttributes(array $attributeCodes): array
    {
        $attributes = array_map(
            fn (string $code) => $this->eavConfig->getAttribute(Product::ENTITY, $code),
            array_values(array_diff($attributeCodes, self::NEVER_CLEARED))
        );

        return array_values(array_filter(
            $attributes,
            static fn ($attribute): bool => $attribute instanceof Attribute
                && $attribute->getId()
                && !$attribute->isStatic()
                && !$attribute->isScopeGlobal()
        ));
    }

    /**
     * @param list<Attribute> $attributes
     * @return array<string, array<int, string>> table => attribute id => code
     */
    private function byTable(array $attributes): array
    {
        $tables = [];
        foreach ($attributes as $attribute) {
            $tables[(string)$attribute->getBackendTable()][(int)$attribute->getId()] = (string)$attribute->getAttributeCode();
        }

        return $tables;
    }

    /**
     * @return array<int, string> store id => "Dutch (nl)"
     */
    private function storeNames(): array
    {
        $names = [];
        foreach ($this->storeManager->getStores() as $store) {
            $names[(int)$store->getId()] = sprintf('%s (%s)', $store->getName(), $store->getCode());
        }

        return $names;
    }
}
