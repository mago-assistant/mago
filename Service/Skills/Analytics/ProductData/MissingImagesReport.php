<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\ProductData;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use MagoAssistant\Mago\Service\Skills\Catalog\CategoryData\ScopedAttributeJoin;
use MagoAssistant\Mago\Service\Skills\ResultLimit;

/**
 * Issue #383: the products a store view shows without an image, where product_debug media_gallery
 * answers for one SKU at a time. A product counts when its gallery is empty, when every gallery
 * image is hidden in the store view, or when no image is set there for a role the store view's
 * theme shows (#394, see ThemeImageRoles): what media_gallery flags for a single product.
 *
 * Only the database is read. Whether the files are still on disk is a stat per product, which is too
 * slow for a catalog.
 *
 * @phpstan-type ProductDetails array{sku:string,name:string,type:string,status:string,visibility:string}
 * @phpstan-type StoreResult array{count:int,reasons:array<int,string>,missing_roles:array<int,list<string>>}
 */
class MissingImagesReport
{
    public const REASON_NO_GALLERY = 'no_gallery';
    public const REASON_ALL_DISABLED = 'all_disabled';
    public const REASON_NO_ROLE_IMAGE = 'no_role_image';

    /**
     * What Magento stores for an image role that is deliberately left empty
     */
    private const NO_IMAGE = 'no_selection';

    /** @var array<string,StoreResult> Results of store views that show the same products and images */
    private array $results = [];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadataPool,
        private readonly EavConfig $eavConfig,
        private readonly Visibility $visibility,
        private readonly ScopedAttributeJoin $attributeJoin
    ) {
    }

    /**
     * How many products miss an image in the store view, and the first of them by SKU.
     *
     * Only the listed products are fetched, so a large catalog never loads every id into memory.
     *
     * @param list<string> $roles Image roles the store view's theme shows, see ThemeImageRoles
     * @param string|null $type Product type to check, every type when null
     * @return StoreResult Count, and product id => reason for at most $limit products, with the roles
     *     that have no image for those that show images
     */
    public function forStore(
        int $storeId,
        int $websiteId,
        array $roles,
        bool $onlyLive,
        ?string $type,
        int $limit
    ): array {
        // A store view without its own image role, gallery, status or visibility values shows the
        // default scope ones, so those of one website share one result: the scan is the expensive part.
        $scopeStoreId = $this->hasOwnValues($storeId, $roles, $onlyLive) ? $storeId : 0;
        $limit = max(1, min($limit, ResultLimit::MAX));
        // The website only narrows the live products; every product is the same list in each of them
        $key = implode('/', [
            $onlyLive ? $websiteId : 0,
            (int)$onlyLive,
            $scopeStoreId,
            implode(',', $roles),
            (string)$type,
            $limit,
        ]);

        return $this->results[$key] ??= $this->scan($scopeStoreId, $websiteId, $roles, $onlyLive, $type, $limit);
    }

    /**
     * @param list<string> $roles
     * @return StoreResult
     */
    private function scan(int $storeId, int $websiteId, array $roles, bool $onlyLive, ?string $type, int $limit): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['cpe' => $this->resource->getTableName('catalog_product_entity')], ['entity_id'])
            ->order('cpe.sku ASC');

        $linkField = $this->linkField();
        /** @var array<string,string> $noImage role => SQL condition: no image is set for it */
        $noImage = [];
        foreach ($roles as $role) {
            $noImage[$role] = sprintf(
                '(%1$s IS NULL OR %1$s IN (%2$s))',
                $this->attributeJoin->join($select, Product::ENTITY, $role, 'cpe', $linkField, $storeId),
                $connection->quote(['', self::NO_IMAGE])
            );
        }
        $shownImage = $this->hasImage($storeId);
        $select->columns([
            'reason' => new \Zend_Db_Expr(sprintf(
                'CASE WHEN NOT %s THEN %s WHEN NOT %s THEN %s ELSE %s END',
                $this->hasImage(null),
                $connection->quote(self::REASON_NO_GALLERY),
                $shownImage,
                $connection->quote(self::REASON_ALL_DISABLED),
                $connection->quote(self::REASON_NO_ROLE_IMAGE)
            )),
            'missing_roles' => new \Zend_Db_Expr($this->missingRoles($noImage)),
        ])->where(implode(' OR ', ['NOT ' . $shownImage, ...array_values($noImage)]));

        if ($type !== null) {
            $select->where('cpe.type_id = ?', $type);
        }
        if ($onlyLive) {
            $this->onlyLive($select, $storeId, $websiteId);
        }

        $count = clone $select;
        $count->reset(Select::COLUMNS)->reset(Select::ORDER)->columns(['count' => new \Zend_Db_Expr('COUNT(*)')]);

        $reasons = [];
        $missingRoles = [];
        foreach ($connection->fetchAll($select->limit($limit)) as $row) {
            $productId = (int)$row['entity_id'];
            $reasons[$productId] = (string)$row['reason'];
            if ($reasons[$productId] === self::REASON_NO_ROLE_IMAGE) {
                $missingRoles[$productId] = explode(',', (string)$row['missing_roles']);
            }
        }

        return [
            'count' => (int)$connection->fetchOne($count),
            'reasons' => $reasons,
            'missing_roles' => $missingRoles,
        ];
    }

    /**
     * SQL expression: the roles without an image, comma separated
     *
     * @param array<string,string> $noImage Role => SQL condition that no image is set for it
     */
    private function missingRoles(array $noImage): string
    {
        if ($noImage === []) {
            return "''";
        }

        $connection = $this->resource->getConnection();
        $roles = [];
        foreach ($noImage as $role => $condition) {
            $roles[] = sprintf('CASE WHEN %s THEN %s END', $condition, $connection->quote($role));
        }

        return sprintf("CONCAT_WS(',', %s)", implode(', ', $roles));
    }

    /**
     * SKU, name, type, status and visibility of the given products in a store view.
     *
     * @param list<int> $productIds
     * @return array<int,ProductDetails>
     */
    public function details(array $productIds, int $storeId): array
    {
        if ($productIds === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['cpe' => $this->resource->getTableName('catalog_product_entity')], ['entity_id', 'sku', 'type_id'])
            ->where('cpe.entity_id IN (?)', $productIds);

        $linkField = $this->linkField();
        $values = [];
        foreach (['name', 'status', 'visibility'] as $code) {
            $values[$code] = $this->attributeJoin->join($select, Product::ENTITY, $code, 'cpe', $linkField, $storeId);
        }
        $select->columns([
            'name' => new \Zend_Db_Expr(sprintf('COALESCE(%s, \'\')', $values['name'])),
            'status' => new \Zend_Db_Expr($values['status']),
            'visibility' => new \Zend_Db_Expr($values['visibility']),
        ]);

        $details = [];
        foreach ($connection->fetchAll($select) as $row) {
            $details[(int)$row['entity_id']] = [
                'sku' => (string)$row['sku'],
                'name' => (string)$row['name'],
                'type' => (string)$row['type_id'],
                'status' => (int)$row['status'] === Status::STATUS_ENABLED ? 'enabled' : 'disabled',
                'visibility' => (string)$this->visibility->getOptionText((int)$row['visibility']),
            ];
        }

        return $details;
    }

    /**
     * Whether what the store view shows can differ from the default scope: its own image role or
     * gallery values, or for the live products its own status or visibility values.
     *
     * @param list<string> $roles
     */
    private function hasOwnValues(int $storeId, array $roles, bool $onlyLive): bool
    {
        if ($this->attributeJoin->hasStoreValues(Product::ENTITY, $roles, $storeId)
            || ($onlyLive && $this->attributeJoin->hasStoreValues(Product::ENTITY, ['status', 'visibility'], $storeId))
        ) {
            return true;
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(
                $this->resource->getTableName('catalog_product_entity_media_gallery_value'),
                [new \Zend_Db_Expr('1')]
            )
            ->where('store_id = ?', $storeId)
            ->limit(1);

        return (bool)$connection->fetchOne($select);
    }

    /**
     * SQL condition: the product has a gallery image, or with a store view one that is not hidden in it.
     *
     * Read the way Magento loads a gallery: the rows of the media_gallery attribute that are not
     * disabled themselves, each hidden by the store view's value with the default scope one as fallback.
     */
    private function hasImage(?int $storeId): string
    {
        $connection = $this->resource->getConnection();
        $linkField = $this->linkField();
        $images = $connection->select()
            ->from(
                ['mgvte' => $this->resource->getTableName('catalog_product_entity_media_gallery_value_to_entity')],
                [new \Zend_Db_Expr('1')]
            )
            ->join(
                ['mg' => $this->resource->getTableName('catalog_product_entity_media_gallery')],
                'mg.value_id = mgvte.value_id AND mg.disabled = 0'
                    . $connection->quoteInto(' AND mg.attribute_id = ?', $this->galleryAttributeId()),
                []
            )
            ->where(sprintf('mgvte.%1$s = cpe.%1$s', $linkField));

        if ($storeId !== null) {
            $hidden = [];
            foreach (['s' => $storeId, 'd' => 0] as $suffix => $scope) {
                $alias = 'mgv_' . $suffix;
                $images->joinLeft(
                    [$alias => $this->resource->getTableName('catalog_product_entity_media_gallery_value')],
                    sprintf(
                        '%1$s.value_id = mgvte.value_id AND %1$s.%2$s = mgvte.%2$s AND %1$s.store_id = %3$d',
                        $alias,
                        $linkField,
                        $scope
                    ),
                    []
                );
                $hidden[] = $alias . '.disabled';
            }
            $images->where(sprintf('COALESCE(%s, 0) = 0', implode(', ', $hidden)));
        }

        return 'EXISTS (' . $images . ')';
    }

    /**
     * Enabled and visible in the catalog in the store view, and in its website.
     */
    private function onlyLive(Select $select, int $storeId, int $websiteId): void
    {
        $connection = $this->resource->getConnection();
        $select->join(
            ['cpw' => $this->resource->getTableName('catalog_product_website')],
            $connection->quoteInto('cpw.product_id = cpe.entity_id AND cpw.website_id = ?', $websiteId),
            []
        );

        $linkField = $this->linkField();
        $status = $this->attributeJoin->join($select, Product::ENTITY, 'status', 'cpe', $linkField, $storeId);
        $visibility = $this->attributeJoin->join($select, Product::ENTITY, 'visibility', 'cpe', $linkField, $storeId);
        $select->where($status . ' = ?', Status::STATUS_ENABLED)
            ->where($visibility . ' IN (?)', $this->visibility->getVisibleInCatalogIds());
    }

    private function galleryAttributeId(): int
    {
        return (int)$this->eavConfig->getAttribute(Product::ENTITY, 'media_gallery')->getAttributeId();
    }

    private function linkField(): string
    {
        return $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
    }
}
