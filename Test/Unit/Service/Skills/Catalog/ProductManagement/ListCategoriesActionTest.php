<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\ProductManagement;

use Magento\Catalog\Model\Indexer\Category\Product\TableMaintainer;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Service\Skills\Catalog\CategoryData\ActiveStores;
use MagoAssistant\Mago\Service\Skills\Catalog\CategoryData\CategoryTree;
use MagoAssistant\Mago\Service\Skills\Catalog\CategoryData\SalableProducts;
use MagoAssistant\Mago\Service\Skills\Catalog\CategoryData\ScopedAttributeJoin;
use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\ListCategoriesAction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ListCategoriesActionTest extends TestCase
{
    /** @var list<Select> */
    private array $queries = [];

    #[Test]
    public function noActiveViewsNeedNoCategoryQuery(): void
    {
        $action = new ListCategoriesAction($this->activeStores([]), $this->categoryTree());

        self::assertSame(['categories' => []], $action->execute([], 1));
        self::assertSame([], $this->queries);
    }

    #[Test]
    public function aSingleViewResolvesBreadcrumbsInOneScopedQuery(): void
    {
        $result = $this->action([
            $this->node(5, '1/2/5', 'Men'),
            $this->node(6, '1/2/5/6', 'Shoes'),
        ])->execute(['action' => 'list_categories'], 1);

        self::assertSame(
            [
                ['id' => 5, 'name' => 'Men', 'path' => 'Men'],
                ['id' => 6, 'name' => 'Shoes', 'path' => 'Men > Shoes'],
            ],
            $result['categories']
        );
        self::assertCount(1, $this->queries);
        $joins = $this->queries[0]->getPart(Select::FROM);
        self::assertStringContainsString('name_s.store_id = 1', $joins['name_s']['joinCondition']);
    }

    #[Test]
    public function inactiveCategoriesAreExcluded(): void
    {
        $result = $this->action([
            $this->node(5, '1/2/5', 'Men'),
            $this->node(7, '1/2/7', 'Archived', false),
        ])->execute(['action' => 'list_categories'], 1);

        self::assertSame([5], array_column($result['categories'], 'id'));
    }

    #[Test]
    public function twoQueriesGiveEachCategoryThePathOfItsFirstEnabledView(): void
    {
        $stores = $this->activeStores(['default' => 2, 'other' => 3, 'nl' => 2, 'de' => 2]);
        $tree = $this->categoryTree([
            ['entity_id' => 5, 'path' => '1/2/5', 'store_id' => 0, 'value' => 'Men'],
            ['entity_id' => 5, 'path' => '1/2/5', 'store_id' => 3, 'value' => 'Heren'],
            ['entity_id' => 6, 'path' => '1/2/5/6', 'store_id' => 0, 'value' => 'Shoes'],
            ['entity_id' => 6, 'path' => '1/2/5/6', 'store_id' => 3, 'value' => 'Schoenen'],
            ['entity_id' => 6, 'path' => '1/2/5/6', 'store_id' => 4, 'value' => 'Schuhe'],
            ['entity_id' => 7, 'path' => '1/3/7', 'store_id' => 0, 'value' => 'Sale'],
        ], [
            ['entity_id' => 5, 'path' => '1/2/5', 'store_id' => 0, 'value' => 1],
            ['entity_id' => 6, 'path' => '1/2/5/6', 'store_id' => 0, 'value' => 1],
            ['entity_id' => 6, 'path' => '1/2/5/6', 'store_id' => 1, 'value' => 0],
            ['entity_id' => 7, 'path' => '1/3/7', 'store_id' => 0, 'value' => 0],
            ['entity_id' => 7, 'path' => '1/3/7', 'store_id' => 2, 'value' => 1],
        ]);

        $result = (new ListCategoriesAction($stores, $tree))->execute([], 1);

        self::assertSame([
            ['id' => 5, 'name' => 'Men', 'path' => 'Men'],
            ['id' => 7, 'name' => 'Sale', 'path' => 'Sale'],
            ['id' => 6, 'name' => 'Schoenen', 'path' => 'Heren > Schoenen'],
        ], $result['categories']);
        self::assertCount(2, $this->queries);
        foreach ($this->queries as $query) {
            $join = $query->getPart(Select::FROM)['v']['joinCondition'];
            self::assertStringContainsString('v.row_id = cc.row_id', $join);
            self::assertStringContainsString('v.store_id IN (0, 1, 2, 3, 4)', $join);
            self::assertStringContainsString('CAST(v.value AS BINARY) <> d.value', $join);
        }
    }

    #[Test]
    public function viewsInheritingTheDefaultsShareOneTreePerRoot(): void
    {
        $tree = $this->categoryTree([
            ['entity_id' => 10, 'path' => '1/2/10', 'store_id' => 0, 'value' => 'Sale'],
            ['entity_id' => 20, 'path' => '1/3/20', 'store_id' => 0, 'value' => 'Clearance'],
        ], [
            ['entity_id' => 10, 'path' => '1/2/10', 'store_id' => 0, 'value' => 1],
            ['entity_id' => 20, 'path' => '1/3/20', 'store_id' => 0, 'value' => 1],
        ]);

        $trees = iterator_to_array($tree->listingTrees([5 => 2, 8 => 2, 3 => 3, 9 => 2]));

        self::assertSame([5, 3], array_keys($trees));
        self::assertSame([10], array_keys($trees[5]));
        self::assertSame([20], array_keys($trees[3]));
        self::assertCount(2, $this->queries);
    }

    #[Test]
    public function everyResultFieldIsClassified(): void
    {
        $action = $this->action([$this->node(5, '1/2/5', 'Men')]);
        $result = $action->execute(['action' => 'list_categories'], 1);
        $keys = array_merge(array_keys($result), array_keys($result['categories'][0]));

        $classified = array_keys($action->getFieldClassification());
        self::assertSame([], array_diff($keys, $classified, ['categories']));
    }

    /**
     * @param list<array<string,mixed>> $nodes
     */
    private function action(array $nodes): ListCategoriesAction
    {
        return new ListCategoriesAction($this->activeStores(['default' => 2]), $this->categoryTree($nodes));
    }

    /**
     * @param array<string,int> $rootByStoreCode
     */
    private function activeStores(array $rootByStoreCode): ActiveStores
    {
        $stores = [];
        $rootByGroupId = [];
        $id = 1;
        foreach ($rootByStoreCode as $code => $rootId) {
            $stores[] = $this->store($id, $code);
            $rootByGroupId[$id] = $rootId;
            $id++;
        }

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);
        $storeManager->method('getGroup')->willReturnCallback(function (string $groupId) use ($rootByGroupId): GroupInterface {
            $group = $this->createStub(GroupInterface::class);
            $group->method('getRootCategoryId')->willReturn($rootByGroupId[(int)$groupId]);
            return $group;
        });

        return new ActiveStores($storeManager);
    }

    /**
     * @param list<array<string,mixed>> $names Names, or complete nodes for a single store view
     * @param list<array<string,mixed>> $flags
     */
    private function categoryTree(array $names = [], array $flags = []): CategoryTree
    {
        $adapter = $this->createStub(Mysql::class);
        $renderer = $this->createStub(SelectRenderer::class);
        $adapter->method('select')->willReturnCallback(static fn (): Select => new Select($adapter, $renderer));
        $adapter->method('quoteInto')->willReturnCallback(static fn (string $sql, mixed $value): string =>
            str_replace('?', is_array($value) ? implode(', ', $value) : "'$value'", $sql)
        );
        $adapter->method('getIfNullSql')->willReturnCallback(
            static fn (string $store, string $default): \Zend_Db_Expr => new \Zend_Db_Expr("IFNULL($store, $default)")
        );
        $adapter->method('fetchAll')->willReturnCallback(function (Select $select) use ($names, $flags): array {
            $this->queries[] = $select;
            $values = $select->getPart(Select::FROM)['v'] ?? null;
            return $values && $values['tableName'] === 'catalog_category_entity_int' ? $flags : $names;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);
        $metadata = $this->createStub(EntityMetadataInterface::class);
        $metadata->method('getLinkField')->willReturn('row_id');
        $pool = $this->createStub(MetadataPool::class);
        $pool->method('getMetadata')->willReturn($metadata);
        $eav = $this->createStub(EavConfig::class);
        $eav->method('getAttribute')->willReturnCallback(function (string $entity, string $code): AbstractAttribute {
            $attribute = $this->createStub(AbstractAttribute::class);
            $ids = ['name' => 45, 'is_active' => 46, 'display_mode' => 52, 'is_anchor' => 54];
            $type = in_array($code, ['name', 'display_mode'], true) ? 'varchar' : 'int';
            $attribute->method('getAttributeId')->willReturn($ids[$code]);
            $attribute->method('getBackendTable')->willReturn($entity . '_entity_' . $type);
            return $attribute;
        });

        return new CategoryTree(
            $resource,
            $pool,
            new ScopedAttributeJoin($resource, $eav),
            $this->createStub(TableMaintainer::class),
            $this->createStub(Visibility::class),
            $this->createStub(SalableProducts::class)
        );
    }

    private function store(int $id, string $code): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);
        $store->method('getIsActive')->willReturn(true);
        $store->method('getStoreGroupId')->willReturn($id);

        return $store;
    }

    /**
     * @return array{entity_id:int,path:string,level:int,name:string,is_active:bool,is_anchor:bool,display_mode:string}
     */
    private function node(int $id, string $path, string $name, bool $isActive = true): array
    {
        return [
            'entity_id' => $id,
            'path' => $path,
            'level' => count(explode('/', $path)) - 1,
            'name' => $name,
            'is_active' => $isActive,
            'is_anchor' => false,
            'display_mode' => 'PRODUCTS',
        ];
    }
}
