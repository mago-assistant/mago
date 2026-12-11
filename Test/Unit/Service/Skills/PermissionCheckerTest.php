<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MagoAssistant\Mago\Service\Skills\PermissionChecker;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PermissionCheckerTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    /**
     * @param array<string,string> $rows skill_name => permission, as mago_skill_permission holds them
     */
    private function checker(array $rows): PermissionChecker
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchPairs')->willReturn($rows);

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new PermissionChecker($resource, new FakeAuthorization());
    }

    /**
     * isAllowed() falls back to the module-wide assistant grant when no row exists - which the
     * FakeAuthorization answers yes to. isExplicitlyAllowed() does not: holding the assistant at
     * all is not the same as having been given this tool.
     */
    #[Test]
    public function withoutARowTheFallbackAllowsButTheExplicitCheckDoesNot(): void
    {
        $checker = $this->checker([]);

        self::assertTrue($checker->isAllowed(self::ADMIN_USER_ID, 'issue_tracker'));
        self::assertFalse($checker->isExplicitlyAllowed(self::ADMIN_USER_ID, 'issue_tracker'));
    }

    #[Test]
    public function aReadRowAllowsReadsOnly(): void
    {
        $checker = $this->checker(['issue_tracker' => 'read']);

        self::assertTrue($checker->isExplicitlyAllowed(self::ADMIN_USER_ID, 'issue_tracker', 'read'));
        self::assertFalse($checker->isExplicitlyAllowed(self::ADMIN_USER_ID, 'issue_tracker', 'write'));
    }

    #[Test]
    public function aWriteRowAllowsBoth(): void
    {
        $checker = $this->checker(['issue_tracker' => 'write']);

        self::assertTrue($checker->isExplicitlyAllowed(self::ADMIN_USER_ID, 'issue_tracker', 'read'));
        self::assertTrue($checker->isExplicitlyAllowed(self::ADMIN_USER_ID, 'issue_tracker', 'write'));
    }

    #[Test]
    public function aDisabledRowRefusesBothAndBeatsTheFallback(): void
    {
        $checker = $this->checker(['issue_tracker' => 'disabled']);

        self::assertFalse($checker->isAllowed(self::ADMIN_USER_ID, 'issue_tracker'));
        self::assertFalse($checker->isExplicitlyAllowed(self::ADMIN_USER_ID, 'issue_tracker'));
    }

    /**
     * A tool that is off until granted is on once an active admin holds a read or write row. The
     * query asks for exactly that: a Disabled row is a row but switches nothing on, and the row of
     * a deleted or deactivated admin is joined away.
     */
    #[Test]
    public function aSkillIsGrantedToSomeoneOnlyThroughAReadOrWriteRowOfAnActiveAdmin(): void
    {
        $conditions = [];
        $from = [];
        $joins = [];
        $select = $this->createStub(Select::class);
        $select->method('limit')->willReturnSelf();
        $select->method('from')->willReturnCallback(static function (array $table) use (&$from, $select): Select {
            $from = $table;

            return $select;
        });
        $select->method('join')->willReturnCallback(
            static function (array $table, string $on, array $columns) use (&$joins, $select): Select {
                $joins[] = [$table, $on, $columns];

                return $select;
            }
        );
        $select->method('where')->willReturnCallback(
            static function (string $condition, mixed $value) use (&$conditions, $select): Select {
                $conditions[$condition] = $value;

                return $select;
            }
        );
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls('12', false);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $checker = new PermissionChecker($resource, new FakeAuthorization());

        self::assertTrue($checker->isGrantedToAnyone('rma'));
        self::assertFalse($checker->isGrantedToAnyone('rma'));
        self::assertSame(['sp' => 'mago_skill_permission'], $from);
        self::assertSame(
            [['u' => 'admin_user'], 'u.user_id = sp.admin_user_id AND u.is_active = 1', []],
            $joins[0]
        );
        self::assertSame(['sp.skill_name = ?' => 'rma', 'sp.permission IN (?)' => ['read', 'write']], $conditions);
    }

    #[Test]
    public function theStoredRowsOfASkillAreKeyedByAdminUser(): void
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchPairs')->willReturn(['3' => 'read', '4' => 'disabled']);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        self::assertSame(
            [3 => 'read', 4 => 'disabled'],
            (new PermissionChecker($resource, new FakeAuthorization()))->permissionsFor('rma')
        );
    }
}
