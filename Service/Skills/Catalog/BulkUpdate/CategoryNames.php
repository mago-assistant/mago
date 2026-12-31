<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Catalog\CatalogEntityLink;

class CategoryNames implements CategoryNamesInterface
{
    /** The root and the store's root category are not part of a path a merchant reads */
    private const HIDDEN_LEVELS = 2;

    /** @var array<int, string> */
    private array $names = [];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly CatalogEntityLink $entityLink
    ) {
    }

    public function names(array $categoryIds): array
    {
        $missing = array_values(array_diff($categoryIds, array_keys($this->names)));
        if ($missing !== []) {
            $this->load($missing);
        }

        return array_intersect_key($this->names, array_flip($categoryIds));
    }

    /**
     * @param list<int> $categoryIds
     */
    private function load(array $categoryIds): void
    {
        $connection = $this->resourceConnection->getConnection();
        $paths = $connection->fetchPairs(
            $connection->select()
                ->from($this->resourceConnection->getTableName('catalog_category_entity'), ['entity_id', 'path'])
                ->where('entity_id IN (?)', $categoryIds)
        );
        $pathIds = array_map(
            static fn (string $path): array => array_slice(array_map('intval', explode('/', $path)), self::HIDDEN_LEVELS),
            array_map('strval', $paths)
        );
        $names = $this->rawNames(array_values(array_unique(array_merge([], ...array_values($pathIds)))));

        foreach ($pathIds as $id => $ids) {
            $this->names[(int)$id] = implode(' > ', array_filter(array_map(static fn (int $part): string => $names[$part] ?? '', $ids)));
        }
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    private function rawNames(array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $link = $this->entityLink->field(CategoryInterface::class);
        $select = $connection->select()
            ->from(['e' => $this->resourceConnection->getTableName('catalog_category_entity')], ['entity_id'])
            ->join(
                ['v' => $this->resourceConnection->getTableName('catalog_category_entity_varchar')],
                sprintf('v.%1$s = e.%1$s AND v.store_id = 0', $link),
                ['value']
            )
            ->join(['a' => $this->resourceConnection->getTableName('eav_attribute')], "a.attribute_id = v.attribute_id AND a.attribute_code = 'name'", [])
            ->join(
                ['t' => $this->resourceConnection->getTableName('eav_entity_type')],
                "t.entity_type_id = a.entity_type_id AND t.entity_type_code = 'catalog_category'",
                []
            )
            ->where('e.entity_id IN (?)', $categoryIds);
        $this->entityLink->onlyCurrentVersion($select, 'e', CategoryInterface::class);

        return array_map('strval', $connection->fetchPairs($select));
    }
}
