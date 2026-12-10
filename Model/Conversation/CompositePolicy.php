<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Conversation;

use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;

/**
 * Asks every registered policy and takes the strictest answer. With none registered it allows
 * everything, which is what Mago did before policies existed.
 */
class CompositePolicy implements ConversationPolicyInterface
{
    /**
     * @param ConversationPolicyInterface[] $policies
     */
    public function __construct(private readonly array $policies = [])
    {
    }

    public function filterListed(array $conversationIds, int $adminUserId): array
    {
        $listed = $conversationIds;
        foreach ($this->policies as $policy) {
            $listed = array_intersect($listed, $policy->filterListed($listed, $adminUserId));
        }

        // The caller's own order, as a plain list, whatever a policy returned
        return array_values($listed);
    }

    public function assertWritable(int $conversationId, int $adminUserId): void
    {
        foreach ($this->policies as $policy) {
            $policy->assertWritable($conversationId, $adminUserId);
        }
    }
}
