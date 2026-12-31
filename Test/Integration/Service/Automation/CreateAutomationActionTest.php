<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Automation;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the AI hears back after the admin approved an automation on its card
 */
final class CreateAutomationActionTest extends TestCase
{
    private const AUTOMATION_TABLE = 'mago_automation';

    private ResourceConnection $resourceConnection;
    private ?int $automationId = null;

    protected function setUp(): void
    {
        $this->resourceConnection = MagentoObjectManager::get()->get(ResourceConnection::class);
    }

    protected function tearDown(): void
    {
        if ($this->automationId !== null) {
            $this->resourceConnection->getConnection()->delete(
                $this->resourceConnection->getTableName(self::AUTOMATION_TABLE),
                ['entity_id = ?' => $this->automationId]
            );
        }
    }

    #[Test]
    public function theAiHearsWhatTheAdminApprovedSoItDoesNotGuess(): void
    {
        $action = MagentoObjectManager::get()->create('MagoCreateHealthCheckAction');
        self::assertInstanceOf(ActionInterface::class, $action);

        $result = $action->execute([
            'name' => 'Mago integration test check',
            'checks' => [['type' => 'cron_job', 'job_code' => 'mago_integration_test_job', 'max_hours' => 2]],
            'schedule' => ['frequency' => 'hourly', 'time' => '00:00'],
        ], $this->adminUserId());
        $this->automationId = isset($result['automation_id']) ? (int)$result['automation_id'] : null;

        self::assertTrue($result['success'] ?? false, json_encode($result) ?: '');
        self::assertStringContainsString('mago_integration_test_job', implode(' ', $result['approved_by_admin'] ?? []));
        self::assertStringContainsString('do not guess', $result['note'] ?? '');
    }

    private function adminUserId(): int
    {
        $connection = $this->resourceConnection->getConnection();

        return (int)$connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName('admin_user'), ['MIN(user_id)'])->where('is_active = 1')
        );
    }
}
