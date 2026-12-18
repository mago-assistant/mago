<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Job;

use MagoAssistant\Mago\Api\Job\ItemStatus;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Catalog\CatalogEntityLink;

/**
 * The items of one job as the job page shows them, each with the changes the change log kept for it.
 * Problems first: items that failed or need checking come before the rest. A job whose changes wait
 * for approval shows every item: an admin approves all of them at once, so must be able to see all.
 */
class JobItemList
{
    public const PAGE_SIZE = 200;

    private const STATUS_ORDER = "FIELD(i.status, 'proposed', 'unverified', 'failed', 'running', 'approved', 'pending', 'applied', 'checked', 'rejected', 'expired', 'skipped', 'not_started')";
    private const PRODUCT_ENTITY = 'product';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly CatalogEntityLink $entityLink
    ) {
    }

    /**
     * With content staging a product has a row per version: join only the live one, so an item is
     * listed once. It sits in the join, not in WHERE, so items that are not products stay listed.
     */
    private function liveVersionCondition(): string
    {
        return $this->entityLink->field(ProductInterface::class) === 'entity_id'
            ? ''
            : ' AND product.created_in <= UNIX_TIMESTAMP() AND product.updated_in > UNIX_TIMESTAMP()';
    }

    /**
     * @return list<array{entity_id: string, entity_type: string, entity_ref: string, label: ?string, name: ?string, sku: ?string, payload: ?string, status: string, message: ?string, processed_at: ?string, changes: ?string}>
     */
    public function forJob(int $jobId, bool $isShowingAll = false): array
    {
        $select = $this->select($jobId)
            ->order(new \Zend_Db_Expr(self::STATUS_ORDER))
            ->order('i.entity_id ASC');
        if (!$isShowingAll) {
            $select->limit(self::PAGE_SIZE);
        }

        return array_values($this->resourceConnection->getConnection()->fetchAll($select));
    }

    /**
     * Every item in its own place while the admin reviews them: sorted by status, a row the admin
     * just rejected jumped away and the next click landed on another product
     *
     * @return list<array{entity_id: string, entity_type: string, entity_ref: string, label: ?string, name: ?string, sku: ?string, payload: ?string, status: string, message: ?string, processed_at: ?string, changes: ?string}>
     */
    public function forReview(int $jobId): array
    {
        return array_values($this->resourceConnection->getConnection()->fetchAll($this->select($jobId)->order('i.entity_id ASC')));
    }

    /**
     * The job's products with one status, in their own order, the first page of them
     *
     * @return list<array{entity_id: string, entity_type: string, entity_ref: string, label: ?string, name: ?string, sku: ?string, payload: ?string, status: string, message: ?string, processed_at: ?string, changes: ?string}>
     */
    public function withStatus(int $jobId, ItemStatus $status): array
    {
        return array_values($this->resourceConnection->getConnection()->fetchAll(
            $this->select($jobId)->where('i.status = ?', $status->value)->order('i.entity_id ASC')->limit(self::PAGE_SIZE)
        ));
    }

    private function select(int $jobId): \Magento\Framework\DB\Select
    {
        $connection = $this->resourceConnection->getConnection();

        return $connection->select()
            ->from(
                ['i' => $this->resourceConnection->getTableName('mago_job_item')],
                ['entity_id', 'entity_type', 'entity_ref', 'label', 'status', 'message', 'processed_at', 'payload']
            )
            ->joinLeft(
                ['c' => $this->resourceConnection->getTableName('mago_change_log')],
                'c.job_item_id = i.entity_id AND c.entity_id = (SELECT MAX(c2.entity_id) FROM '
                . $this->resourceConnection->getTableName('mago_change_log')
                . ' c2 WHERE c2.job_item_id = i.entity_id)',
                ['changes']
            )
            ->joinLeft(
                ['product' => $this->resourceConnection->getTableName('catalog_product_entity')],
                $connection->quoteInto('product.entity_id = i.entity_ref AND i.entity_type = ?', self::PRODUCT_ENTITY)
                    . $this->liveVersionCondition(),
                ['sku' => 'product.sku']
            )
            ->joinLeft(
                ['name' => $this->resourceConnection->getTableName('catalog_product_entity_varchar')],
                sprintf('name.%1$s = product.%1$s AND name.store_id = 0', $this->entityLink->field(ProductInterface::class))
                    . $connection->quoteInto(' AND name.attribute_id = ?', $this->nameAttributeId()),
                ['name' => 'name.value']
            )
            ->where('i.job_id = ?', $jobId);
    }

    private function nameAttributeId(): int
    {
        $connection = $this->resourceConnection->getConnection();

        return (int)$connection->fetchOne(
            $connection->select()
                ->from(['a' => $this->resourceConnection->getTableName('eav_attribute')], ['attribute_id'])
                ->join(
                    ['t' => $this->resourceConnection->getTableName('eav_entity_type')],
                    "t.entity_type_id = a.entity_type_id AND t.entity_type_code = 'catalog_product'",
                    []
                )
                ->where('a.attribute_code = ?', 'name')
        );
    }
}
