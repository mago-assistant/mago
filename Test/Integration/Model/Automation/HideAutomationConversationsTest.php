<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Automation;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Automation\NewAutomation;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;
use MagoAssistant\Mago\Model\Automation\AutomationRepositoryInterface;
use MagoAssistant\Mago\Service\Conversation\ListedConversations;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The chat history lists the admin's own conversations, not the answers of their scheduled questions
 */
final class HideAutomationConversationsTest extends TestCase
{
    private const ADMIN_USER_ID = 555303;

    protected function tearDown(): void
    {
        $resource = MagentoObjectManager::get()->get(ResourceConnection::class);
        $resource->getConnection()->delete($resource->getTableName('mago_automation'), ['admin_user_id = ?' => self::ADMIN_USER_ID]);
        $resource->getConnection()->delete($resource->getTableName('mago_conversation'), ['admin_user_id = ?' => self::ADMIN_USER_ID]);
    }

    #[Test]
    public function theChatHistoryLeavesOutAnswersOfScheduledQuestions(): void
    {
        $objectManager = MagentoObjectManager::get();
        $conversations = $objectManager->get(ConversationRepositoryInterface::class);
        $automations = $objectManager->get(AutomationRepositoryInterface::class);
        $own = $conversations->create(self::ADMIN_USER_ID);
        $answer = $conversations->create(self::ADMIN_USER_ID);
        $automationId = $automations->create(
            new NewAutomation(self::ADMIN_USER_ID, 'Daily revenue', 'scheduled_prompt', [], Schedule::fromArray(['frequency' => Schedule::DAILY, 'time' => '08:00']), Recipients::fromArray([])),
            new \DateTimeImmutable('+1 day')
        );
        $runId = $automations->startRun($automationId);
        $resource = $objectManager->get(ResourceConnection::class);
        $resource->getConnection()->update($resource->getTableName('mago_automation_run'), ['conversation_id' => $answer], ['entity_id = ?' => $runId]);

        $listed = $objectManager->create(ListedConversations::class)->forUser(self::ADMIN_USER_ID);

        self::assertSame([$own], array_map(static fn (array $row): int => (int)$row['entity_id'], $listed));
    }
}
