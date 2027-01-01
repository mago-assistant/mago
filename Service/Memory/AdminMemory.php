<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Memory;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;

/**
 * What one admin asked Mago to remember: report defaults, saved only after the admin approved them, used only
 * while that admin keeps memory switched on. A saved value fills a report input the request left out; it never
 * starts a call or grants access, so the report's own permission check still decides on every use.
 *
 * The records survive chat cleanup: they belong to the admin, not to a conversation.
 *
 * Every change raises the admin's memory version: an edit, a forget, a clear, switching off or on. A save card
 * carries the version it was shown with, so a card left open in another tab, or in a reopened conversation,
 * cannot overwrite or recreate a value that changed since.
 */
class AdminMemory
{
    public const LOW_STOCK_THRESHOLD = 'product_data.low_stock.threshold';

    /**
     * Every value memory can hold. A key not listed here is refused, so nothing a model writes can become a
     * preference record.
     *
     * @var array<string, array{tool: string, action: string, param: string, label: string, unit: string,
     *      default: int, min: int, max: int, acl: string}>
     */
    public const DEFINITIONS = [
        self::LOW_STOCK_THRESHOLD => [
            'tool' => 'product_data',
            'action' => 'low_stock',
            'param' => 'threshold',
            'label' => 'Low-stock threshold',
            'unit' => 'units',
            'default' => 5,
            'min' => 1,
            'max' => 1000000,
            'acl' => 'Magento_Catalog::products',
        ],
    ];

    private const MEMORY_TABLE = 'mago_memory';
    private const PREFERENCE_TABLE = 'mago_memory_preference';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function isEnabled(int $adminUserId): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return (bool)$connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::MEMORY_TABLE), 'is_enabled')
                ->where('admin_user_id = ?', $adminUserId)
        );
    }

    /**
     * Switching memory off keeps the saved values, so switching it back on restores them; Forget and Clear
     * remove them.
     *
     * @throws StaleMemoryException
     */
    public function setEnabled(int $adminUserId, bool $enabled, ?int $expectedVersion = null): void
    {
        $this->change($adminUserId, $expectedVersion, function () use ($adminUserId, $enabled): void {
            $this->resourceConnection->getConnection()->insertOnDuplicate(
                $this->resourceConnection->getTableName(self::MEMORY_TABLE),
                ['admin_user_id' => $adminUserId, 'is_enabled' => (int)$enabled, 'version' => 0],
                ['is_enabled']
            );
        });
    }

    /**
     * Raised on every change to the admin's memory; 0 before the first
     */
    public function version(int $adminUserId): int
    {
        $connection = $this->resourceConnection->getConnection();

        return (int)$connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::MEMORY_TABLE), 'version')
                ->where('admin_user_id = ?', $adminUserId)
        );
    }

    /**
     * The saved value, or null when there is none or memory is off
     */
    public function recall(int $adminUserId, string $key): ?int
    {
        if (!isset(self::DEFINITIONS[$key]) || !$this->isEnabled($adminUserId)) {
            return null;
        }

        return $this->saved($adminUserId)[$key] ?? null;
    }

    /**
     * Every saved value of the admin, also while memory is off, for My Memory to show
     *
     * @return array<string, int> Value by key, only keys that are still defined
     */
    public function saved(int $adminUserId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchPairs(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::PREFERENCE_TABLE), ['preference_key', 'value'])
                ->where('admin_user_id = ?', $adminUserId)
        );

        return array_map('intval', array_intersect_key($rows, self::DEFINITIONS));
    }

    /**
     * @throws InvalidPreferenceException when the key is unknown or the value is not a whole number in range
     */
    /**
     * @param int|null $expectedVersion The version the card or page was shown with; null skips the check
     * @throws InvalidPreferenceException when the key or value is refused
     * @throws StaleMemoryException when the memory changed since $expectedVersion
     */
    public function save(int $adminUserId, string $key, mixed $value, ?int $expectedVersion = null): int
    {
        $value = $this->validate($key, $value);
        $this->change($adminUserId, $expectedVersion, function () use ($adminUserId, $key, $value): void {
            $this->resourceConnection->getConnection()->insertOnDuplicate(
                $this->resourceConnection->getTableName(self::PREFERENCE_TABLE),
                ['admin_user_id' => $adminUserId, 'preference_key' => $key, 'value' => $value],
                ['value']
            );
        });

        return $value;
    }

    /**
     * @throws StaleMemoryException
     */
    public function forget(int $adminUserId, string $key, ?int $expectedVersion = null): void
    {
        $this->change($adminUserId, $expectedVersion, function () use ($adminUserId, $key): void {
            $this->resourceConnection->getConnection()->delete(
                $this->resourceConnection->getTableName(self::PREFERENCE_TABLE),
                ['admin_user_id = ?' => $adminUserId, 'preference_key = ?' => $key]
            );
        });
    }

    /**
     * @throws StaleMemoryException
     */
    public function clear(int $adminUserId, ?int $expectedVersion = null): void
    {
        $this->change($adminUserId, $expectedVersion, function () use ($adminUserId): void {
            $this->resourceConnection->getConnection()->delete(
                $this->resourceConnection->getTableName(self::PREFERENCE_TABLE),
                ['admin_user_id = ?' => $adminUserId]
            );
        });
    }

    /**
     * Runs the change and raises the version in one transaction, after locking the admin's memory row and
     * checking it still has the version the request was made with
     *
     * @throws StaleMemoryException
     */
    private function change(int $adminUserId, ?int $expectedVersion, callable $change): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::MEMORY_TABLE);
        $connection->beginTransaction();
        try {
            $current = (int)$connection->fetchOne(
                $connection->select()
                    ->from($table, 'version')
                    ->where('admin_user_id = ?', $adminUserId)
                    ->forUpdate()
            );
            if ($expectedVersion !== null && $expectedVersion !== $current) {
                throw new StaleMemoryException(__(
                    'Your memory changed after this was shown, in My Memory or in another tab. Nothing was saved.'
                ));
            }
            $change();
            $connection->insertOnDuplicate(
                $table,
                ['admin_user_id' => $adminUserId, 'is_enabled' => 0, 'version' => 1],
                ['version' => new Expression('version + 1')]
            );
            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();
            throw $throwable;
        }
    }

    /**
     * The value as it would be stored
     *
     * @throws InvalidPreferenceException
     */
    public function validate(string $key, mixed $value): int
    {
        $definition = self::DEFINITIONS[$key] ?? null;
        if ($definition === null) {
            throw new InvalidPreferenceException(__('Mago cannot remember "%1".', $key));
        }

        $number = is_int($value) || (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)
            ? (int)$value
            : null;
        if ($number === null || $number < $definition['min'] || $number > $definition['max']) {
            throw new InvalidPreferenceException(__(
                'The %1 must be a whole number from %2 to %3.',
                mb_strtolower($definition['label']),
                $definition['min'],
                $definition['max']
            ));
        }

        return $number;
    }

    /**
     * The tool input with a saved value in each report input the request left out
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function fillDefaults(string $toolName, array $input, ?int $adminUserId): array
    {
        if ($adminUserId === null) {
            return $input;
        }

        foreach (self::DEFINITIONS as $key => $definition) {
            if ($definition['tool'] !== $toolName
                || ($input['action'] ?? null) !== $definition['action']
                || isset($input[$definition['param']])
            ) {
                continue;
            }

            $saved = $this->recall($adminUserId, $key);
            if ($saved !== null) {
                $input[$definition['param']] = $saved;
            }
        }

        return $input;
    }
}
