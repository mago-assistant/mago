<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Automation;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\NewAutomation;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Service\Automation\Notification\Notified;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Automations and their runs in the database, the way the cron runner uses them
 */
final class AutomationRepositoryTest extends TestCase
{
    private const ADMIN_USER_ID = 555302;

    private AutomationRepositoryInterface $automations;
    private ResourceConnection $resourceConnection;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->automations = $objectManager->get(AutomationRepositoryInterface::class);
        $this->resourceConnection = $objectManager->get(ResourceConnection::class);
    }

    protected function tearDown(): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName('mago_automation'),
            ['admin_user_id = ?' => self::ADMIN_USER_ID]
        );
    }

    #[Test]
    public function itFindsOnlyActiveAutomationsThatAreDue(): void
    {
        $due = $this->create('Due', '-1 minute');
        $this->create('Later', '+1 hour');
        $paused = $this->create('Paused', '-1 minute');
        $this->automations->changeStatus($paused, AutomationStatus::Paused, 'Paused by michiel.');

        $found = array_filter(
            $this->automations->due($this->now(), 100),
            static fn ($automation): bool => $automation->adminUserId === self::ADMIN_USER_ID
        );

        self::assertSame([$due], array_values(array_map(static fn ($automation): int => $automation->id, $found)));
    }

    #[Test]
    public function itClaimsARunOnceAndNotAfterTheAutomationWasPaused(): void
    {
        $first = $this->create('First', '-1 minute');
        $second = $this->create('Second', '-1 minute');
        $next = $this->now()->modify('+1 day');

        $wasDueAt = $this->automations->nextRunAt($first);
        self::assertNotNull($wasDueAt);

        $firstClaim = $this->automations->claimRun($first, $wasDueAt, $next);
        $secondClaim = $this->automations->claimRun($first, $wasDueAt, $next);
        $this->automations->changeStatus($second, AutomationStatus::Paused, 'Paused by michiel.');
        $pausedClaim = $this->automations->claimRun($second, $this->automations->nextRunAt($second) ?? $this->now(), $next);

        self::assertTrue($firstClaim);
        self::assertFalse($secondClaim);
        self::assertFalse($pausedClaim);
    }

    #[Test]
    public function itKeepsWhoHeardAboutARun(): void
    {
        $automationId = $this->create('Notified', '+1 hour');
        $runId = $this->automations->startRun($automationId);

        $this->automations->finishRun(
            $runId,
            new RunResult(RunStatus::Succeeded, 'Found 2 products.'),
            new Notified(['Michiel Gerritsen'], true)
        );

        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from($this->resourceConnection->getTableName('mago_automation_run'))->where('entity_id = ?', $runId)
        );
        self::assertSame('succeeded', $row['status']);
        self::assertSame('2', (string)$row['notified_count']);
        self::assertSame('Email to Michiel Gerritsen, admin inbox', $row['notified_to']);
    }

    private function create(string $name, string $nextRun): int
    {
        return $this->automations->create(
            new NewAutomation(
                self::ADMIN_USER_ID,
                $name,
                'health_check',
                [],
                Schedule::fromArray(['frequency' => Schedule::DAILY, 'time' => '08:00']),
                Recipients::fromArray([])
            ),
            $this->now()->modify($nextRun)
        );
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
