<?php
/**
 * Copyright © Mago Assistant
 *
 * Seeds background jobs for the job specs and removes them again. Runs inside the Magento container
 * (MAGENTO_ROOT, /var/www/html by default), started by ShopScript.ts:
 *
 *   php jobs.php create '<json>'   prints {"id": <job id>}
 *   php jobs.php delete <title prefix>
 *
 * The job's products point at product ids that do not exist, so approving a change writes nothing
 * to the catalog, and the jobs are review jobs of texts that are already written, so no AI is asked.
 * Every title has to start with "E2E ": delete refuses anything else.
 */
declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;

const TITLE_PREFIX = 'E2E ';
const MISSING_PRODUCT_ID = 2000000000;
const DEFAULT_MAGENTO_ROOT = '/var/www/html';

require (getenv('MAGENTO_ROOT') ?: DEFAULT_MAGENTO_ROOT) . '/app/bootstrap.php';

$connection = Bootstrap::create(BP, $_SERVER)->getObjectManager()->get(ResourceConnection::class)->getConnection();
[, $command, $argument] = $argv + [null, '', ''];

function adminUserId(\Magento\Framework\DB\Adapter\AdapterInterface $connection): int
{
    $username = getenv('ADMIN_USERNAME') ?: 'michiel';

    return (int)$connection->fetchOne('SELECT user_id FROM admin_user WHERE username = ?', [$username]);
}

function createJob(\Magento\Framework\DB\Adapter\AdapterInterface $connection, array $spec): int
{
    if (!str_starts_with((string)$spec['title'], TITLE_PREFIX)) {
        throw new InvalidArgumentException('A seeded job title starts with "' . TITLE_PREFIX . '"');
    }
    $items = $spec['items'];
    $counts = array_count_values(array_column($items, 'status'));
    $connection->insert('mago_job', [
        'type' => 'product_update',
        'admin_user_id' => adminUserId($connection),
        'title' => $spec['title'],
        'definition' => json_encode([
            'summary' => ['E2E: a seeded review job, its products do not exist.'],
            'selection' => ['skus' => array_column($items, 'label')],
            'change' => ['generate_text' => ['attribute' => 'meta_description', 'review' => true, 'overwrite' => true], 'store_id' => 0],
        ]),
        'status' => $spec['status'],
        'status_message' => $spec['status_message'] ?? null,
        'total_items' => count($items),
        'applied_items' => $counts['applied'] ?? 0,
        'failed_items' => $counts['failed'] ?? 0,
        'proposed_items' => $counts['proposed'] ?? 0,
        'started_at' => gmdate('Y-m-d H:i:s'),
        'finished_at' => in_array($spec['status'], ['completed', 'failed', 'cancelled'], true) ? gmdate('Y-m-d H:i:s') : null,
    ]);
    $jobId = (int)$connection->lastInsertId('mago_job');

    foreach ($items as $index => $item) {
        $connection->insert('mago_job_item', [
            'job_id' => $jobId,
            'entity_type' => 'product',
            'entity_ref' => (string)(MISSING_PRODUCT_ID + $jobId * 100 + $index),
            'label' => $item['label'],
            'status' => $item['status'],
            'message' => $item['message'] ?? null,
            'payload' => json_encode(isset($item['old']) ? [
                'proposal' => ['meta_description' => $item['new']],
                'proposed_changes' => [['field' => 'meta_description', 'old' => $item['old'], 'new' => $item['new']]],
            ] : []),
            'processed_at' => $item['status'] === 'pending' ? null : gmdate('Y-m-d H:i:s'),
        ]);
    }

    return $jobId;
}

match ($command) {
    'create' => print(json_encode(['id' => createJob($connection, json_decode($argument, true, 512, JSON_THROW_ON_ERROR))])),
    'delete' => print(json_encode(['deleted' => str_starts_with($argument, TITLE_PREFIX)
        ? $connection->delete('mago_job', ['title LIKE ?' => addcslashes($argument, '%_') . '%'])
        : throw new InvalidArgumentException('Only jobs whose title starts with "' . TITLE_PREFIX . '" are deleted')])),
    default => throw new InvalidArgumentException('Usage: jobs.php create <json> | delete <title prefix>'),
};
