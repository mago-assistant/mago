<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Job;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use MagoAssistant\Mago\Api\Job\NewJob;
use MagoAssistant\Mago\Api\Job\NewJobItem;
use MagoAssistant\Mago\Model\Job\JobRepositoryInterface;
use MagoAssistant\Mago\Service\Job\JobRunner;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;

/**
 * Jobs of a made-up admin user, so a test finds only its own and can remove everything it made.
 * While a fixture is in use it holds the job runner's lock: cron or the queue consumer of the dev shop
 * would otherwise pick up a queued test job and change it under the test.
 */
final class JobFixture
{
    public const ADMIN_USER_ID = 555301;
    public const JOB_TYPE = 'product_update';

    /** Longer than a cron slice of the runner, so a run that is busy finishes first */
    private const LOCK_WAIT_SECONDS = 30;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly JobRepositoryInterface $jobs
    ) {
        $this->lockManager()->lock(JobRunner::LOCK_NAME, self::LOCK_WAIT_SECONDS);
    }

    /**
     * @param array<string, string> $productsBySku sku => product id
     */
    public function createJob(array $productsBySku, bool $awaitsApproval = false, string $title = 'Integration test job', ?\DateTimeImmutable $startsAt = null): int
    {
        return $this->jobs->create(new NewJob(
            self::JOB_TYPE,
            self::ADMIN_USER_ID,
            $title,
            ['change' => ['set_values' => ['status' => '1'], 'store_id' => 0]],
            array_map(
                static fn (string $sku, string $productId): NewJobItem => new NewJobItem('product', $productId, [], $sku),
                array_keys($productsBySku),
                array_values($productsBySku)
            ),
            null,
            null,
            null,
            $awaitsApproval,
            $startsAt
        ));
    }

    /**
     * @return array<string, string> sku => product id, for the first simple products of the catalog
     */
    public function products(int $count): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_map('strval', $connection->fetchPairs(
            $connection->select()
                ->from($this->resourceConnection->getTableName('catalog_product_entity'), ['sku', 'entity_id'])
                ->where('type_id = ?', 'simple')
                ->order('entity_id ASC')
                ->limit($count)
        ));
    }

    public function removeEverything(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->delete($this->resourceConnection->getTableName('mago_change_log'), ['admin_user_id = ?' => self::ADMIN_USER_ID]);
        $connection->delete($this->resourceConnection->getTableName('mago_job'), ['admin_user_id = ?' => self::ADMIN_USER_ID]);
        $this->lockManager()->unlock(JobRunner::LOCK_NAME);
    }

    private function lockManager(): LockManagerInterface
    {
        return MagentoObjectManager::get()->get(LockManagerInterface::class);
    }
}
