<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\CategoryData;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Indexer\Category\Product\TableMaintainer;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;

/**
 * The categories below a store's root category with their store view values, in tree order.
 *
 * @phpstan-type CategoryNode array{path:string,level:int,name:string,is_active:bool,is_anchor:bool,
 *     display_mode:string}
 * @phpstan-type CategoryLabel array{path:string,name:string,is_active:bool}
 */
class CategoryTree
{
    private const PATH_SEPARATOR = ' > ';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadataPool,
        private readonly ScopedAttributeJoin $attributeJoin,
        private readonly TableMaintainer $categoryIndexTables,
        private readonly Visibility $visibility,
        private readonly SalableProducts $salableProducts
    ) {
    }

    /**
     * Root categories sit directly below the tree root (id 1).
     */
    public static function rootPath(int $rootCategoryId): string
    {
        return Category::TREE_ROOT_ID . '/' . $rootCategoryId;
    }

    /**
     * Every category below the root, the root itself left out, falling back to the default scope.
     *
     * @return array<int,CategoryNode>
     */
    public function below(int $storeId, int $rootCategoryId): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['cc' => $this->resource->getTableName('catalog_category_entity')], ['entity_id', 'path', 'level'])
            ->where('cc.path LIKE ?', self::rootPath($rootCategoryId) . '/%')
            ->order('cc.path ASC');

        $linkField = $this->metadataPool->getMetadata(CategoryInterface::class)->getLinkField();
        $values = [];
        foreach (['name', 'is_active', 'is_anchor', 'display_mode'] as $code) {
            $values[$code] = $this->attributeJoin->join($select, Category::ENTITY, $code, 'cc', $linkField, $storeId);
        }
        $select->columns([
            'name' => new \Zend_Db_Expr(sprintf('COALESCE(%s, \'\')', $values['name'])),
            'is_active' => new \Zend_Db_Expr(sprintf('COALESCE(%s, 0)', $values['is_active'])),
            'is_anchor' => new \Zend_Db_Expr(sprintf('COALESCE(%s, 0)', $values['is_anchor'])),
            'display_mode' => new \Zend_Db_Expr(sprintf('COALESCE(%s, \'\')', $values['display_mode'])),
        ]);

        $categories = [];
        foreach ($connection->fetchAll($select) as $row) {
            $categories[(int)$row['entity_id']] = [
                'path' => (string)$row['path'],
                'level' => (int)$row['level'],
                'name' => (string)$row['name'],
                'is_active' => (int)$row['is_active'] === 1,
                'is_anchor' => (int)$row['is_anchor'] === 1,
                'display_mode' => (string)$row['display_mode'],
            ];
        }

        return $categories;
    }

    /**
     * The names and enabled flags for list_categories, in store view order. Views that
     * inherit both attributes share one tree per root, at the first such view's position.
     *
     * @param array<int,int> $roots Store id => root category id
     * @return iterable<int,array<int,CategoryLabel>>
     */
    public function listingTrees(array $roots): iterable
    {
        if ($roots === []) {
            return;
        }
        if (count($roots) === 1) {
            $storeId = array_key_first($roots);
            yield $storeId => $this->below($storeId, $roots[$storeId]);
            return;
        }

        // A single join across both attributes would multiply translations by visibility overrides.
        $defaults = [];
        $overrides = [];
        foreach (['name', 'is_active'] as $code) {
            foreach ($this->labelRows($roots, $code) as $row) {
                $id = (int)$row['entity_id'];
                $rootId = (int)explode('/', $row['path'], 3)[1];
                $storeId = (int)$row['store_id'];
                $defaults[$rootId][$id] ??= ['path' => $row['path'], 'name' => '', 'is_active' => false];
                $value = $code === 'name'
                    ? ['name' => (string)$row['value']]
                    : ['is_active' => (int)$row['value'] === 1];
                if ($storeId === 0) {
                    $defaults[$rootId][$id] = $value + $defaults[$rootId][$id];
                } elseif ($roots[$storeId] === $rootId && $row['value'] !== null) {
                    $overrides[$storeId][$id] = $value + ($overrides[$storeId][$id] ?? []);
                }
            }
        }

        $listedDefaults = [];
        foreach ($roots as $storeId => $rootId) {
            if (!isset($overrides[$storeId])) {
                if (isset($listedDefaults[$rootId])) {
                    continue;
                }
                $listedDefaults[$rootId] = true;
            }
            $tree = $defaults[$rootId] ?? [];
            foreach ($overrides[$storeId] ?? [] as $id => $values) {
                $tree[$id] = $values + $tree[$id];
            }
            yield $storeId => $tree;
        }
    }

    /**
     * @param array<int,int> $roots Store id => root category id
     * @return array<int,array{entity_id:int,path:string,store_id:?int,value:int|string|null}>
     */
    private function labelRows(array $roots, string $code): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['cc' => $this->resource->getTableName('catalog_category_entity')], ['entity_id', 'path'])
            ->order('cc.path ASC');
        foreach (array_unique($roots) as $rootId) {
            $select->orWhere('cc.path LIKE ?', self::rootPath($rootId) . '/%');
        }
        $linkField = $this->metadataPool->getMetadata(CategoryInterface::class)->getLinkField();
        $this->attributeJoin->joinStoreValues($select, Category::ENTITY, $code, 'cc', $linkField, array_keys($roots));

        return $connection->fetchAll($select);
    }

    /**
     * Products the storefront lists in each category, from the store view's category product index:
     * enabled, in the website, visible in the catalog, and for an anchor category its subcategories' too.
     * The index keeps out-of-stock products, so those are left out here when the store hides them.
     *
     * @param int $storeId
     * @param int $websiteId
     * @param int[] $categoryIds
     * @return array<int, int> Category id => product count
     */
    public function storefrontProductCounts(int $storeId, int $websiteId, array $categoryIds): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->categoryIndexTables->getMainTable($storeId);
        if ($categoryIds === [] || !$connection->isTableExists($table)) {
            return [];
        }

        $select = $connection->select()
            ->from(
                ['idx' => $table],
                ['category_id', 'products' => new \Zend_Db_Expr('COUNT(DISTINCT idx.product_id)')]
            )
            ->where('idx.category_id IN (?)', $categoryIds)
            ->where('idx.visibility IN (?)', $this->visibility->getVisibleInCatalogIds())
            ->group('idx.category_id');
        if ($this->salableProducts->hidesOutOfStock()) {
            $select->join(
                ['cpe' => $this->resource->getTableName('catalog_product_entity')],
                'cpe.entity_id = idx.product_id',
                []
            );
            $select->where($this->salableProducts->joinSalable($select, $websiteId));
        }

        return array_map('intval', $connection->fetchPairs($select));
    }

    /**
     * Ids in a category path above the category itself, root first.
     *
     * @return list<int>
     */
    public static function ancestorIds(string $path, int $categoryId): array
    {
        $ids = array_map('intval', explode('/', $path));

        return array_values(array_filter($ids, static fn (int $id): bool => $id !== $categoryId));
    }

    /**
     * Names from below the store root down to the category, e.g. "Men > Shoes > Sale".
     *
     * @param array<int,array{name:string}> $categories
     */
    public static function breadcrumb(array $categories, string $path, int $categoryId, int $rootCategoryId): string
    {
        $names = [];
        foreach ([...self::ancestorIds($path, $categoryId), $categoryId] as $id) {
            if (isset($categories[$id]) && $id !== $rootCategoryId) {
                $names[] = $categories[$id]['name'];
            }
        }

        return implode(self::PATH_SEPARATOR, $names);
    }
}
