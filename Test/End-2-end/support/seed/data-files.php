<?php
/**
 * Copyright © Mago Assistant
 *
 * Removes the spreadsheets a spec uploaded through mago/chat/uploadData. Runs inside the Magento
 * container (MAGENTO_ROOT, /var/www/html by default), started by ShopScript.ts:
 *
 *   php data-files.php delete <file name prefix>
 *
 * Only names starting with "e2e-" are removed, so an admin's own uploads are never touched.
 */
declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;

const FILE_NAME_PREFIX = 'e2e-';
const DEFAULT_MAGENTO_ROOT = '/var/www/html';

require (getenv('MAGENTO_ROOT') ?: DEFAULT_MAGENTO_ROOT) . '/app/bootstrap.php';

[, $command, $prefix] = $argv + [null, '', ''];
if ($command !== 'delete' || !str_starts_with($prefix, FILE_NAME_PREFIX)) {
    throw new InvalidArgumentException('Usage: data-files.php delete <file name prefix starting with "' . FILE_NAME_PREFIX . '">');
}

$connection = Bootstrap::create(BP, $_SERVER)->getObjectManager()->get(ResourceConnection::class)->getConnection();

print(json_encode(['deleted' => $connection->delete('mago_data_file', ['file_name LIKE ?' => addcslashes($prefix, '%_') . '%'])]));
