<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Conversation\ConversationNotWritableException;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;

/**
 * A policy that hides and freezes the conversation ids it was given.
 */
final class FakeConversationPolicy implements ConversationPolicyInterface
{
    /** @var int[] */
    public array $adminsSeen = [];

    /**
     * @param int[] $hidden ids left out of a listing
     * @param int[] $frozen ids that refuse a write
     * @param int[] $adds ids it returns although it was not given them
     */
    public function __construct(
        private readonly array $hidden = [],
        private readonly array $frozen = [],
        private readonly array $adds = [],
        private readonly string $message = 'This conversation is read only.'
    ) {
    }

    public function filterListed(array $conversationIds, int $adminUserId): array
    {
        $this->adminsSeen[] = $adminUserId;

        return [...array_diff($conversationIds, $this->hidden), ...$this->adds];
    }

    public function assertWritable(int $conversationId, int $adminUserId): void
    {
        $this->adminsSeen[] = $adminUserId;
        if (in_array($conversationId, $this->frozen, true)) {
            throw new ConversationNotWritableException($this->message);
        }
    }
}
