<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Memory;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Memory\AdminMemory;
use MagoAssistant\Mago\Service\Memory\StaleMemoryException;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Saved values live in the database per admin, survive switching memory off, and go with the admin
 */
final class AdminMemoryTest extends TestCase
{
    private ResourceConnection $resourceConnection;
    private AdminMemory $memory;

    protected function setUp(): void
    {
        $this->resourceConnection = MagentoObjectManager::get()->get(ResourceConnection::class);
        $this->memory = MagentoObjectManager::get()->get(AdminMemory::class);
        $this->resourceConnection->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->resourceConnection->getConnection()->rollBack();
    }

    #[Test]
    public function eachAdminKeepsTheirOwnValue(): void
    {
        $owner = $this->admin('owner');
        $colleague = $this->admin('colleague');
        $this->memory->setEnabled($owner, true);
        $this->memory->setEnabled($colleague, true);

        $this->memory->save($owner, AdminMemory::LOW_STOCK_THRESHOLD, 20);
        $this->memory->save($owner, AdminMemory::LOW_STOCK_THRESHOLD, '25');

        self::assertSame(25, $this->memory->recall($owner, AdminMemory::LOW_STOCK_THRESHOLD));
        self::assertNull($this->memory->recall($colleague, AdminMemory::LOW_STOCK_THRESHOLD));

        $this->memory->setEnabled($owner, false);
        self::assertNull($this->memory->recall($owner, AdminMemory::LOW_STOCK_THRESHOLD));
        self::assertSame([AdminMemory::LOW_STOCK_THRESHOLD => 25], $this->memory->saved($owner));

        $this->memory->forget($owner, AdminMemory::LOW_STOCK_THRESHOLD);
        self::assertSame([], $this->memory->saved($owner));
    }

    #[Test]
    public function deletingTheAdminDeletesTheirMemory(): void
    {
        $owner = $this->admin('deleted');
        $this->memory->setEnabled($owner, true);
        $this->memory->save($owner, AdminMemory::LOW_STOCK_THRESHOLD, 20);

        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName('admin_user'),
            ['user_id = ?' => $owner]
        );

        self::assertFalse($this->memory->isEnabled($owner));
        self::assertSame([], $this->memory->saved($owner));
    }

    #[Test]
    public function aChangeMadeWithAnOlderVersionIsRefusedAndChangesNothing(): void
    {
        $owner = $this->admin('versioned');
        $this->memory->setEnabled($owner, true);
        $shown = $this->memory->version($owner);
        $this->memory->save($owner, AdminMemory::LOW_STOCK_THRESHOLD, 20, $shown);
        $this->memory->forget($owner, AdminMemory::LOW_STOCK_THRESHOLD);

        try {
            $this->memory->save($owner, AdminMemory::LOW_STOCK_THRESHOLD, 30, $shown + 1);
            self::fail('A card shown before the forget saved anyway');
        } catch (StaleMemoryException) {
            self::assertSame([], $this->memory->saved($owner));
        }
        self::assertSame($shown + 2, $this->memory->version($owner));
        self::assertTrue($this->memory->isEnabled($owner), 'Saving and forgetting leave memory on');
    }

    private function admin(string $name): int
    {
        $table = $this->resourceConnection->getTableName('admin_user');
        $this->resourceConnection->getConnection()->insert($table, [
            'firstname' => 'Mago',
            'lastname' => ucfirst($name),
            'email' => 'mago-434-' . $name . '@example.com',
            'username' => 'mago434' . $name,
            'password' => 'not-a-login',
            'is_active' => 1,
        ]);

        return (int)$this->resourceConnection->getConnection()->lastInsertId($table);
    }
}
