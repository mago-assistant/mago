<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Analytics\ProductData;

use Magento\Catalog\Model\Product\Visibility;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Platform\Quote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\ColumnsRenderer;
use Magento\Framework\DB\Select\FromRenderer;
use Magento\Framework\DB\Select\LimitRenderer;
use Magento\Framework\DB\Select\OrderRenderer;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\DB\Select\WhereRenderer;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use MagoAssistant\Mago\Service\Skills\Analytics\ProductData\MissingImagesReport;
use MagoAssistant\Mago\Service\Skills\Catalog\CategoryData\ScopedAttributeJoin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The database adapter is stubbed, but the selects are rendered by Magento's own renderers, so the
 * tests read the SQL the report would send.
 */
final class MissingImagesReportTest extends TestCase
{
    private const ANY_IMAGE = 'EXISTS (SELECT 1 FROM `catalog_product_entity_media_gallery_value_to_entity` AS `mgvte` '
        . 'INNER JOIN `catalog_product_entity_media_gallery` AS `mg` '
        . 'ON mg.value_id = mgvte.value_id AND mg.disabled = 0 AND mg.attribute_id = 90 '
        . 'WHERE (mgvte.entity_id = cpe.entity_id))';

    private const BASE_IMAGE = 'IFNULL(image_s.value, image_d.value)';

    private const VALUE_TABLES = [
        'catalog_product_entity_varchar',
        'catalog_product_entity_media_gallery_value',
        'catalog_product_entity_int',
    ];

    /** @var list<string> */
    private array $queries = [];

    /** @var list<array<string,string>> What the product scan returns */
    private array $scanRows = [];

    /** @var list<array<string,mixed>> */
    private array $fetchAll = [];

    /** @var int What the count query returns */
    private int $count = 0;

    /** @var list<string> The value tables a store view has its own rows in */
    private array $storeValueTables = self::VALUE_TABLES;

    /** @var string The column that links a product to its values */
    private string $linkField = 'entity_id';

    /**
     * A product counts without a gallery image the store view shows, or without an image for one of
     * the roles; the reason names the first of the three that applies.
     */
    #[Test]
    public function productsWithoutAShownImageOrABaseImageAreFoundWithTheirReason(): void
    {
        $this->scanRows = [
            ['entity_id' => '7', 'reason' => MissingImagesReport::REASON_ALL_DISABLED, 'missing_roles' => ''],
        ];
        $this->count = 4;

        $result = $this->report()->forStore(3, 2, ['image'], false, null, 50);

        self::assertSame(
            ['count' => 4, 'reasons' => [7 => MissingImagesReport::REASON_ALL_DISABLED], 'missing_roles' => []],
            $result
        );
        $sql = $this->scanQueries()[0];
        self::assertStringContainsString(
            'CASE WHEN NOT ' . self::ANY_IMAGE . " THEN 'no_gallery' WHEN NOT EXISTS",
            $sql
        );
        self::assertStringContainsString("THEN 'all_disabled' ELSE 'no_role_image' END AS `reason`", $sql);
        self::assertStringContainsString('WHERE (NOT EXISTS (SELECT 1', $sql);
        self::assertStringContainsString(
            ' OR (' . self::BASE_IMAGE . ' IS NULL OR ' . self::BASE_IMAGE . " IN ('', 'no_selection')))",
            $sql
        );
        self::assertStringContainsString('image_s.attribute_id = 87 AND image_s.store_id = 3', $sql);
        self::assertStringContainsString('ORDER BY `cpe`.`sku` ASC', $sql);
        self::assertStringEndsWith('LIMIT 50', $sql);
    }

    /**
     * #394: every role the theme shows is checked, and a product showing images names the roles
     * that have none
     */
    #[Test]
    public function everyRoleIsCheckedAndTheOnesWithoutAnImageAreNamed(): void
    {
        $this->scanRows = [
            ['entity_id' => '7', 'reason' => MissingImagesReport::REASON_NO_ROLE_IMAGE,
                'missing_roles' => 'small_image,thumbnail'],
            ['entity_id' => '8', 'reason' => MissingImagesReport::REASON_NO_GALLERY,
                'missing_roles' => 'image,small_image,thumbnail'],
        ];

        $result = $this->report()->forStore(3, 2, ['image', 'small_image', 'thumbnail'], false, null, 50);

        self::assertSame(
            [7 => MissingImagesReport::REASON_NO_ROLE_IMAGE, 8 => MissingImagesReport::REASON_NO_GALLERY],
            $result['reasons']
        );
        self::assertSame([7 => ['small_image', 'thumbnail']], $result['missing_roles']);
        $sql = $this->scanQueries()[0];
        $noImage = [];
        foreach (['image', 'small_image', 'thumbnail'] as $role) {
            self::assertStringContainsString($role . '_s.store_id = 3', $sql);
            $value = 'IFNULL(' . $role . '_s.value, ' . $role . '_d.value)';
            $noImage[$role] = '(' . $value . ' IS NULL OR ' . $value . " IN ('', 'no_selection'))";
        }
        self::assertStringContainsString(' OR ' . implode(' OR ', $noImage) . ')', $sql);
        self::assertStringContainsString(
            "CONCAT_WS(',', CASE WHEN " . $noImage['image'] . " THEN 'image' END, CASE WHEN "
                . $noImage['small_image'] . " THEN 'small_image' END, CASE WHEN " . $noImage['thumbnail']
                . " THEN 'thumbnail' END) AS `missing_roles`",
            $sql
        );
    }

    /**
     * Store views whose themes show other roles do not share a scan, even with the same values
     */
    #[Test]
    public function storeViewsWhoseThemesShowOtherRolesGetTheirOwnScan(): void
    {
        $this->storeValueTables = [];
        $report = $this->report();
        $report->forStore(1, 1, ['image', 'small_image'], true, null, 50);
        $report->forStore(3, 1, ['main_image', 'small_image'], true, null, 50);
        $report->forStore(4, 1, ['image', 'small_image'], true, null, 50);

        $scans = $this->scanQueries();
        self::assertCount(2, $scans);
        self::assertStringContainsString('main_image_s.store_id = 0', $scans[1]);
    }

    /**
     * Magento hides a gallery image per store view, with the default scope as fallback, and never
     * loads a row that is disabled itself or belongs to another attribute.
     */
    #[Test]
    public function aGalleryImageIsShownUnlessTheStoreViewOrTheDefaultScopeHidesIt(): void
    {
        $this->report()->forStore(3, 2, ['image'], false, null, 50);

        $shown = 'EXISTS (SELECT 1 FROM `catalog_product_entity_media_gallery_value_to_entity` AS `mgvte` '
            . 'INNER JOIN `catalog_product_entity_media_gallery` AS `mg` '
            . 'ON mg.value_id = mgvte.value_id AND mg.disabled = 0 AND mg.attribute_id = 90 '
            . 'LEFT JOIN `catalog_product_entity_media_gallery_value` AS `mgv_s` '
            . 'ON mgv_s.value_id = mgvte.value_id AND mgv_s.entity_id = mgvte.entity_id AND mgv_s.store_id = 3 '
            . 'LEFT JOIN `catalog_product_entity_media_gallery_value` AS `mgv_d` '
            . 'ON mgv_d.value_id = mgvte.value_id AND mgv_d.entity_id = mgvte.entity_id AND mgv_d.store_id = 0 '
            . 'WHERE (mgvte.entity_id = cpe.entity_id) AND (COALESCE(mgv_s.disabled, mgv_d.disabled, 0) = 0))';
        $sql = $this->scanQueries()[0];
        self::assertStringContainsString("WHEN NOT " . $shown . " THEN 'all_disabled'", $sql);
        self::assertStringContainsString('WHERE (NOT ' . $shown . ' OR ', $sql);
    }

    /**
     * The count runs the same conditions without loading the products, and only the listed products
     * are fetched: a large catalog never ends up in memory.
     */
    #[Test]
    public function theCountRunsWithoutLoadingTheProducts(): void
    {
        $this->report()->forStore(3, 2, ['image'], false, null, 5);

        $count = array_values(array_filter(
            $this->queries,
            static fn (string $sql): bool => str_contains($sql, 'AS `count`')
        ));
        self::assertCount(1, $count);
        self::assertStringStartsWith('SELECT COUNT(*) AS `count` FROM `catalog_product_entity` AS `cpe`', $count[0]);
        self::assertStringContainsString('WHERE (NOT EXISTS (SELECT 1', $count[0]);
        self::assertStringNotContainsString('ORDER BY', $count[0]);
        self::assertStringEndsWith('LIMIT 5', $this->scanQueries()[0]);
    }

    #[Test]
    public function onlyLiveProductsAreEnabledVisibleInTheCatalogAndInTheWebsite(): void
    {
        $this->report()->forStore(3, 2, ['image'], true, null, 50);

        $sql = $this->scanQueries()[0];
        self::assertStringContainsString('cpw.product_id = cpe.entity_id AND cpw.website_id = 2', $sql);
        self::assertStringContainsString('status_s.store_id = 3', $sql);
        self::assertStringContainsString('(IFNULL(status_s.value, status_d.value) = 1)', $sql);
        self::assertStringContainsString('(IFNULL(visibility_s.value, visibility_d.value) IN (2, 4))', $sql);
    }

    #[Test]
    public function everyProductIsCheckedWhateverItsWebsiteStatusOrVisibility(): void
    {
        $this->report()->forStore(3, 2, ['image'], false, null, 50);

        $sql = $this->scanQueries()[0];
        self::assertStringNotContainsString('catalog_product_website', $sql);
        self::assertStringNotContainsString('status_s', $sql);
        self::assertStringNotContainsString('visibility_s', $sql);
        self::assertStringNotContainsString('type_id', $sql);
    }

    #[Test]
    public function oneProductTypeCanBeChecked(): void
    {
        $this->report()->forStore(3, 2, ['image'], false, 'configurable', 50);

        self::assertStringContainsString("AND (cpe.type_id = 'configurable')", $this->scanQueries()[0]);
    }

    /**
     * Store views without their own image role, gallery, status and visibility values show what the
     * default scope shows: those of one website share one scan, read on the default scope.
     */
    #[Test]
    public function storeViewsShowingTheSameImagesShareOneScan(): void
    {
        $this->storeValueTables = [];
        $report = $this->report();
        $report->forStore(1, 1, ['image'], true, null, 50);
        $report->forStore(3, 1, ['image'], true, null, 50);
        $report->forStore(4, 2, ['image'], true, null, 50);

        $scans = $this->scanQueries();
        self::assertCount(2, $scans);
        self::assertStringContainsString('image_s.store_id = 0', $scans[0]);
        self::assertStringContainsString('mgv_s.store_id = 0', $scans[0]);
        self::assertStringContainsString('cpw.website_id = 2', $scans[1]);
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function valuesOfItsOwn(): array
    {
        return [
            'an image role' => ['catalog_product_entity_varchar', 'image_s.store_id = 3'],
            'a hidden or shown gallery image' => ['catalog_product_entity_media_gallery_value', 'mgv_s.store_id = 3'],
            'a status or visibility' => ['catalog_product_entity_int', 'status_s.store_id = 3'],
        ];
    }

    #[Test]
    #[DataProvider('valuesOfItsOwn')]
    public function aStoreViewWithValuesOfItsOwnGetsItsOwnScan(string $table, string $expected): void
    {
        $this->storeValueTables = [$table];
        $report = $this->report();
        $report->forStore(1, 1, ['image'], true, null, 50);
        $report->forStore(3, 1, ['image'], true, null, 50);

        $scans = $this->scanQueries();
        self::assertCount(2, $scans);
        self::assertStringContainsString($expected, $scans[1]);
    }

    /**
     * Without the live filter neither the website nor a status of its own changes what is listed.
     */
    #[Test]
    public function everyProductIsOneScanForStoreViewsThatOnlyDifferInWhatIsLive(): void
    {
        $this->storeValueTables = ['catalog_product_entity_int'];
        $report = $this->report();
        $report->forStore(1, 1, ['image'], false, null, 50);
        $report->forStore(4, 2, ['image'], false, null, 50);

        self::assertCount(1, $this->scanQueries());
    }

    #[Test]
    public function aProductTypeOrLimitOfItsOwnIsNotAnsweredFromAnotherScan(): void
    {
        $this->storeValueTables = [];
        $report = $this->report();
        $report->forStore(1, 1, ['image'], true, null, 50);
        $report->forStore(1, 1, ['image'], true, 'simple', 50);
        $report->forStore(1, 1, ['image'], true, 'simple', 10);
        $report->forStore(1, 1, ['image'], true, 'simple', 10);

        self::assertCount(3, $this->scanQueries());
    }

    /**
     * Adobe Commerce keys the value and gallery tables on row_id, not on the product id.
     */
    #[Test]
    public function valuesAndGalleryImagesAreJoinedOnTheLinkField(): void
    {
        $this->linkField = 'row_id';

        $this->report()->forStore(3, 2, ['image'], true, null, 50);

        $sql = $this->scanQueries()[0];
        self::assertStringContainsString('WHERE (mgvte.row_id = cpe.row_id)', $sql);
        self::assertStringContainsString('mgv_s.row_id = mgvte.row_id', $sql);
        self::assertStringContainsString('image_s.row_id = cpe.row_id', $sql);
        self::assertStringContainsString('cpw.product_id = cpe.entity_id', $sql);
    }

    #[Test]
    public function detailsGiveTheStoreViewValuesOfTheListedProducts(): void
    {
        $this->fetchAll = [
            [
                'entity_id' => 7,
                'sku' => 'A-1',
                'type_id' => 'simple',
                'name' => 'Helmet',
                'status' => 2,
                'visibility' => 4,
            ],
        ];

        $details = $this->report()->details([7], 3);

        self::assertSame(
            [7 => ['sku' => 'A-1', 'name' => 'Helmet', 'type' => 'simple', 'status' => 'disabled',
                'visibility' => 'Catalog, Search']],
            $details
        );
        self::assertStringContainsString('cpe.entity_id IN (7)', $this->queries[0]);
        self::assertStringContainsString('name_s.store_id = 3', $this->queries[0]);
    }

    #[Test]
    public function noProductsNeedNoDetailsQuery(): void
    {
        self::assertSame([], $this->report()->details([], 1));
        self::assertSame([], $this->queries);
    }

    /**
     * @return list<string> The product scans on one line each, without the store value probes
     */
    private function scanQueries(): array
    {
        return array_values(array_map(
            static fn (string $sql): string => (string)preg_replace('/\s+/', ' ', $sql),
            array_filter($this->queries, static fn (string $sql): bool => str_contains($sql, 'AS `reason`'))
        ));
    }

    private function report(): MissingImagesReport
    {
        $adapter = $this->createStub(Mysql::class);
        $renderer = $this->selectRenderer();
        $adapter->method('select')->willReturnCallback(static fn (): Select => new Select($adapter, $renderer));
        $adapter->method('quote')->willReturnCallback(static fn (mixed $value): string => is_array($value)
            ? implode(', ', array_map(static fn (mixed $v): string => is_int($v) ? (string)$v : "'" . $v . "'", $value))
            : (is_int($value) ? (string)$value : "'" . $value . "'"));
        $adapter->method('quoteInto')->willReturnCallback(
            static fn (string $text, mixed $value): string => str_replace('?', $adapter->quote($value), $text)
        );
        $adapter->method('getIfNullSql')->willReturnCallback(
            static fn (string $expression, string $value): \Zend_Db_Expr => new \Zend_Db_Expr(
                sprintf('IFNULL(%s, %s)', $expression, $value)
            )
        );
        $adapter->method('fetchOne')->willReturnCallback(function (Select $select): string|false {
            $sql = (string)$select;
            $this->queries[] = $sql;
            if (str_contains($sql, 'AS `count`')) {
                return (string)$this->count;
            }
            // A probe for the store view's own rows in one value table
            foreach ($this->storeValueTables as $table) {
                if (str_contains($sql, 'FROM `' . $table . '`')) {
                    return '1';
                }
            }
            return false;
        });
        $adapter->method('limit')->willReturnCallback(
            static fn (string $sql, int $count): string => $sql . ' LIMIT ' . $count
        );
        $adapter->method('fetchAll')->willReturnCallback(function (Select $select): array {
            $sql = (string)$select;
            $this->queries[] = $sql;
            return str_contains($sql, 'AS `reason`') ? $this->scanRows : $this->fetchAll;
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);

        $ids = [
            'name' => 73,
            'image' => 87,
            'small_image' => 88,
            'thumbnail' => 89,
            'media_gallery' => 90,
            'status' => 97,
            'visibility' => 99,
            'main_image' => 180,
        ];
        $eavConfig = $this->createStub(EavConfig::class);
        $eavConfig->method('getAttribute')->willReturnCallback(function (string $entity, string $code) use ($ids) {
            $attribute = $this->createStub(AbstractAttribute::class);
            $attribute->method('getAttributeId')->willReturn($ids[$code]);
            $attribute->method('getBackendTable')->willReturn(
                in_array($code, ['name', 'image', 'small_image', 'thumbnail', 'main_image'], true)
                    ? 'catalog_product_entity_varchar'
                    : 'catalog_product_entity_int'
            );
            return $attribute;
        });

        $metadata = $this->createStub(EntityMetadataInterface::class);
        $metadata->method('getLinkField')->willReturn($this->linkField);
        $metadataPool = $this->createStub(MetadataPool::class);
        $metadataPool->method('getMetadata')->willReturn($metadata);

        return new MissingImagesReport(
            $resource,
            $metadataPool,
            $eavConfig,
            new Visibility($this->createStub(\Magento\Eav\Model\ResourceModel\Entity\Attribute::class)),
            new ScopedAttributeJoin($resource, $eavConfig)
        );
    }

    private function selectRenderer(): SelectRenderer
    {
        $quote = new Quote();
        $parts = [
            ['columns', new ColumnsRenderer($quote)],
            ['from', new FromRenderer($quote)],
            ['where', new WhereRenderer()],
            ['order', new OrderRenderer($quote)],
            ['limitcount', new LimitRenderer()],
        ];
        $renderers = [];
        foreach ($parts as $sort => [$part, $renderer]) {
            $renderers[] = ['renderer' => $renderer, 'sort' => ($sort + 1) * 100, 'part' => $part];
        }

        return new SelectRenderer($renderers);
    }
}
