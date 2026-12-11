<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\LayeredNavigation;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Indexer\CacheContext;
use Magento\Framework\Indexer\IndexerRegistry;
use MagoAssistant\Mago\Service\Error\ErrorReporter;

/**
 * Moves every product from some options of an attribute to one other option, then deletes the
 * emptied options
 *
 * The values are rewritten in the EAV table in one transaction, in every store view, so a merge of
 * thousands of products is not thousands of product saves. That bypasses the save-time indexers, so
 * the indexers that read the values are marked for a rebuild and the products' cache is cleaned.
 */
class OptionMerger
{
    /** Indexers that hold attribute values: layered navigation and search */
    public const INDEXERS = ['catalog_product_attribute', 'catalogsearch_fulltext'];

    /** Value rows updated per query in a multiselect merge */
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly FilterAttributes $filterAttributes,
        private readonly ResourceConnection $resource,
        private readonly ProductAttributeOptionManagementInterface $optionManagement,
        private readonly IndexerRegistry $indexerRegistry,
        private readonly CacheContext $cacheContext,
        private readonly EventManager $eventManager,
        private readonly ErrorReporter $errorReporter
    ) {
    }

    /**
     * @param array $attribute From FilterAttributes::attributes(), an option input
     * @param int $targetId Option the products keep
     * @param int[] $sourceIds Options the products move away from; deleted afterwards
     * @return array{products: int[], not_deleted: int[], follow_up_failed: bool} Entity ids of the products
     *     that changed; options that could not be deleted after their products moved (they are empty now);
     *     whether marking the indexers or cleaning the cache failed after the products moved
     * @throws \Exception When the rewrite fails; nothing is changed then
     */
    public function merge(array $attribute, int $targetId, array $sourceIds): array
    {
        $productIds = array_keys(array_replace(...array_values(
            $this->filterAttributes->productsByOption($attribute, $sourceIds) ?: [[]]
        )));

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_product_entity_' . $attribute['backend_type']);
        $connection->beginTransaction();
        try {
            if ($attribute['input'] === 'multiselect') {
                $this->rewriteLists($table, $attribute['attribute_id'], $targetId, $sourceIds);
            } else {
                $connection->update(
                    $table,
                    ['value' => $targetId],
                    ['attribute_id = ?' => $attribute['attribute_id'], 'value IN (?)' => $sourceIds]
                );
            }
            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            throw $e;
        }

        // The products have moved; an option that will not delete stays behind empty, it does not undo that.
        $notDeleted = [];
        foreach ($sourceIds as $sourceId) {
            try {
                $this->optionManagement->delete($attribute['code'], (string)$sourceId);
            } catch (\Exception) {
                $notDeleted[] = $sourceId;
            }
        }
        // Past the commit nothing rolls back, so a failure here is reported, not thrown.
        $followUpFailed = false;
        try {
            foreach (self::INDEXERS as $indexerId) {
                $this->indexerRegistry->get($indexerId)->invalidate();
            }
            if ($productIds !== []) {
                $this->cacheContext->registerEntities(Product::CACHE_TAG, $productIds);
                $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $this->cacheContext]);
            }
        } catch (\Exception $e) {
            $this->errorReporter->log('layered_navigation merge_options after the merge', $e);
            $followUpFailed = true;
        }

        return ['products' => $productIds, 'not_deleted' => $notDeleted, 'follow_up_failed' => $followUpFailed];
    }

    /**
     * A multiselect stores "12,15,18": swap the source ids for the target, without repeating it. Rows
     * that end up with the same list are written in one query, so the transaction stays short.
     *
     * @param string $table
     * @param int $attributeId
     * @param int $targetId
     * @param int[] $sourceIds
     * @return void
     */
    private function rewriteLists(string $table, int $attributeId, int $targetId, array $sourceIds): void
    {
        $connection = $this->resource->getConnection();
        $matches = array_map(
            static fn (int $sourceId) => $connection->quoteInto('FIND_IN_SET(?, value)', (string)$sourceId),
            $sourceIds
        );
        $rows = $connection->fetchPairs(
            $connection->select()
                ->from($table, ['value_id', 'value'])
                ->where('attribute_id = ?', $attributeId)
                ->where(implode(' OR ', $matches))
        );
        $sources = array_map('strval', $sourceIds);
        $byList = [];
        foreach ($rows as $valueId => $value) {
            $ids = array_map(
                static fn (string $id) => in_array($id, $sources, true) ? (string)$targetId : $id,
                array_map('trim', explode(',', (string)$value))
            );
            $byList[implode(',', array_values(array_unique($ids)))][] = (int)$valueId;
        }
        foreach ($byList as $list => $valueIds) {
            foreach (array_chunk($valueIds, self::BATCH_SIZE) as $batch) {
                $connection->update($table, ['value' => (string)$list], ['value_id IN (?)' => $batch]);
            }
        }
    }
}
