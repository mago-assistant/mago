<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Conversation;

use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;

/**
 * The conversations an administrator is shown in a list: their own, minus what a conversation
 * policy hides. The rows are the repository's, untouched; only the set and not the order changes.
 */
class ListedConversations
{
    public function __construct(
        private readonly ConversationRepositoryInterface $conversationRepository,
        private readonly ConversationPolicyInterface $conversationPolicy
    ) {
    }

    /**
     * @param int $adminUserId
     * @return array<int, array<string, mixed>>
     */
    public function forUser(int $adminUserId): array
    {
        $rows = $this->conversationRepository->getListByUser($adminUserId);

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row['entity_id'];
        }
        $listed = array_flip($this->conversationPolicy->filterListed($ids, $adminUserId));

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => isset($listed[(int)$row['entity_id']])
        ));
    }
}
