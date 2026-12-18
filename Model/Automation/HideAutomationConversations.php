<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Automation;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;

/**
 * Keeps the answers of scheduled questions out of the chat history, so a daily question does not
 * push the admin's own conversations down the list. They stay one click away under "Read the answer"
 * in the automation's run history, and can still be continued there.
 */
class HideAutomationConversations implements ConversationPolicyInterface
{
    private const RUN_TABLE = 'mago_automation_run';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function filterListed(array $conversationIds, int $adminUserId): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $fromAutomations = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from($this->resourceConnection->getTableName(self::RUN_TABLE), ['conversation_id'])
                ->where('conversation_id IN (?)', $conversationIds)
        ));

        return array_values(array_diff(array_map('intval', $conversationIds), $fromAutomations));
    }

    public function assertWritable(int $conversationId, int $adminUserId): void
    {
    }
}
