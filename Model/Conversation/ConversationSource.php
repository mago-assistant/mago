<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Conversation;

use Magento\Framework\App\ResourceConnection;

/**
 * Where a conversation started: the chat panel, or field assist on a form field. The Conversations
 * grid and the statistics tell the two apart with it. Kept apart from the @api
 * ConversationRepositoryInterface, so its implementations do not have to grow a parameter.
 */
class ConversationSource
{
    public const CHAT = 'chat';
    public const INLINE = 'inline';

    private const TABLE = 'mago_conversation';
    private const COLUMN = 'source';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function markInline(int $conversationId): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName(self::TABLE),
            [self::COLUMN => self::INLINE],
            ['entity_id = ?' => $conversationId]
        );
    }
}
