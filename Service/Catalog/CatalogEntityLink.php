<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Catalog;

use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;

/**
 * How EAV value rows link to a product or category: entity_id on Magento Open Source and Mage-OS,
 * row_id on Adobe Commerce with content staging. Staging keeps a catalog entity row per scheduled
 * version, so a query that joins on row_id takes only the version that is live now.
 */
class CatalogEntityLink
{
    private const ENTITY_ID = 'entity_id';

    public function __construct(
        private readonly MetadataPool $metadataPool
    ) {
    }

    /**
     * @param class-string $entityInterface e.g. ProductInterface::class
     */
    public function field(string $entityInterface): string
    {
        return $this->metadataPool->getMetadata($entityInterface)->getLinkField();
    }

    /**
     * Keep only the live version of the entity rows under the alias; nothing to do without staging
     *
     * @param class-string $entityInterface
     */
    public function onlyCurrentVersion(Select $select, string $alias, string $entityInterface): void
    {
        if ($this->field($entityInterface) === self::ENTITY_ID) {
            return;
        }

        $select->where($alias . '.created_in <= UNIX_TIMESTAMP()')->where($alias . '.updated_in > UNIX_TIMESTAMP()');
    }
}
