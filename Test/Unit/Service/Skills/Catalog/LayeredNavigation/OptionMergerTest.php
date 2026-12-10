<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\LayeredNavigation;

use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\Indexer\CacheContext;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Skills\Catalog\LayeredNavigation\FilterAttributes;
use MagoAssistant\Mago\Service\Skills\Catalog\LayeredNavigation\OptionMerger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeEventManager;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The merge writes straight to the EAV tables, so what it writes, and what it leaves alone when a
 * write fails, is pinned here against a connection that records every call
 */
final class OptionMergerTest extends TestCase
{
    private const RESOLUTION = [
        'attribute_id' => 9,
        'code' => 'resolution',
        'label' => 'Resolution',
        'input' => 'select',
        'backend_type' => 'int',
        'is_filterable' => 1,
        'is_filterable_in_search' => false,
        'position' => 3,
        'is_user_defined' => true,
    ];

    private const FEATURES = [
        'attribute_id' => 12,
        'code' => 'features',
        'label' => 'Features',
        'input' => 'multiselect',
        'backend_type' => 'varchar',
    ] + self::RESOLUTION;

    /** @var list<array{string, array<string, mixed>, array<string, mixed>}> Table, values, where */
    private array $updates = [];

    /** @var list<string> Transaction calls in order */
    private array $transaction = [];

    /** @var list<string> Option ids deleted */
    private array $deleted = [];

    /** @var list<string> Indexers marked invalid */
    private array $invalidated = [];

    /** @var array<int, string> Multiselect value rows the merge reads: value id => value */
    private array $listRows = [];

    /** @var list<array{string, mixed}> Where conditions of the multiselect read */
    private array $listConditions = [];

    /** @var bool Whether every value update throws */
    private bool $updateFails = false;

    /** @var bool Whether marking an indexer invalid throws */
    private bool $indexerFails = false;

    /** @var FakeEventManager Records the cache clean event */
    private FakeEventManager $events;

    #[Test]
    public function aSelectMergeRewritesTheSourceValuesOfThisAttributeOnly(): void
    {
        $result = $this->merger()->merge(self::RESOLUTION, 102, [101, 103]);

        self::assertSame(
            [[
                'catalog_product_entity_int',
                ['value' => 102],
                ['attribute_id = ?' => 9, 'value IN (?)' => [101, 103]],
            ]],
            $this->updates
        );
        self::assertSame(['begin', 'commit'], $this->transaction);
        self::assertSame(['101', '103'], $this->deleted);
        self::assertSame(OptionMerger::INDEXERS, $this->invalidated);
        self::assertSame(['clean_cache_by_tags'], $this->events->dispatchedEvents());
        self::assertSame([1, 2, 3], $result['products']);
        self::assertSame([], $result['not_deleted']);
        self::assertFalse($result['follow_up_failed']);
    }

    #[Test]
    public function aMultiselectMergeSwapsTheIdsWithoutRepeatingTheTarget(): void
    {
        $this->listRows = [7 => '294,296,295', 8 => '296', 9 => '12, 294'];

        $this->merger()->merge(self::FEATURES, 295, [294, 296]);

        self::assertSame(
            [
                ['catalog_product_entity_varchar', ['value' => '295'], ['value_id IN (?)' => [7, 8]]],
                ['catalog_product_entity_varchar', ['value' => '12,295'], ['value_id IN (?)' => [9]]],
            ],
            $this->updates
        );
        self::assertSame(
            [['attribute_id = ?', 12], ["FIND_IN_SET('294', value) OR FIND_IN_SET('296', value)", null]],
            $this->listConditions
        );
        self::assertSame(['begin', 'commit'], $this->transaction);
    }

    #[Test]
    public function aFailedWriteRollsBackAndDeletesNothing(): void
    {
        $this->updateFails = true;

        try {
            $this->merger()->merge(self::RESOLUTION, 102, [101, 103]);
            self::fail('The merge should have thrown');
        } catch (\RuntimeException $e) {
            self::assertSame('Deadlock found', $e->getMessage());
        }

        self::assertSame(['begin', 'rollBack'], $this->transaction);
        self::assertSame([], $this->deleted);
        self::assertSame([], $this->invalidated);
        self::assertSame([], $this->events->dispatchedEvents());
    }

    #[Test]
    public function aFailureAfterTheCommitIsReportedNotThrown(): void
    {
        $this->indexerFails = true;

        $result = $this->merger()->merge(self::RESOLUTION, 102, [101, 103]);

        self::assertSame(['begin', 'commit'], $this->transaction);
        self::assertSame(['101', '103'], $this->deleted);
        self::assertTrue($result['follow_up_failed']);
    }

    private function merger(): OptionMerger
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function (string $condition, mixed $value = null) use ($select) {
            $this->listConditions[] = [$condition, $value];
            return $select;
        });

        $connection = $this->createStub(Mysql::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, mixed $value): string => str_replace('?', "'" . $value . "'", $text)
        );
        $connection->method('fetchPairs')->willReturnCallback(fn (): array => $this->listRows);
        $connection->method('beginTransaction')->willReturnCallback(function () use ($connection) {
            $this->transaction[] = 'begin';
            return $connection;
        });
        $connection->method('commit')->willReturnCallback(function () use ($connection) {
            $this->transaction[] = 'commit';
            return $connection;
        });
        $connection->method('rollBack')->willReturnCallback(function () use ($connection) {
            $this->transaction[] = 'rollBack';
            return $connection;
        });
        $connection->method('update')->willReturnCallback(function (string $table, array $values, $where): int {
            if ($this->updateFails) {
                throw new \RuntimeException('Deadlock found');
            }
            $this->updates[] = [$table, $values, $where];
            return 1;
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $filterAttributes = $this->createStub(FilterAttributes::class);
        $filterAttributes->method('productsByOption')->willReturn([
            101 => [1 => 'CAM-1', 2 => 'CAM-2'],
            103 => [2 => 'CAM-2', 3 => 'CAM-3'],
        ]);

        $optionManagement = $this->createStub(ProductAttributeOptionManagementInterface::class);
        $optionManagement->method('delete')->willReturnCallback(function (string $code, string $optionId): bool {
            $this->deleted[] = $optionId;
            return true;
        });

        $indexers = $this->createStub(IndexerRegistry::class);
        $indexers->method('get')->willReturnCallback(function (string $indexerId): IndexerInterface {
            $indexer = $this->createStub(IndexerInterface::class);
            $indexer->method('invalidate')->willReturnCallback(function () use ($indexerId): void {
                if ($this->indexerFails) {
                    throw new \RuntimeException('Indexer table is locked');
                }
                $this->invalidated[] = $indexerId;
            });
            return $indexer;
        });

        $this->events = new FakeEventManager();

        return new OptionMerger(
            $filterAttributes,
            $resource,
            $optionManagement,
            $indexers,
            new CacheContext(),
            $this->events,
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic())
        );
    }
}
