<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Conversation;

/**
 * A rule about which conversations an administrator sees and may continue. Another module uses it
 * to hide or freeze conversations, for example archived ones.
 *
 * Register an implementation in di.xml on MagoAssistant\Mago\Model\Conversation\CompositePolicy:
 *
 *     <argument name="policies" xsi:type="array">
 *         <item name="my_module" xsi:type="object">Vendor\Module\Model\MyPolicy</item>
 *     </argument>
 *
 * With several policies, all of them must agree: a conversation is listed only if every policy
 * lists it, and writable only if no policy refuses it. A policy is asked about conversation ids,
 * never rows, so it does not depend on how Mago stores a conversation.
 *
 * A policy restricts. It cannot show a conversation that does not belong to the administrator,
 * because it only ever sees ids that were already theirs.
 *
 * @api
 */
interface ConversationPolicyInterface
{
    /**
     * Narrow a list of conversation ids that belong to the administrator to those that may be
     * listed. Return a subset: an id that was not passed in is ignored.
     *
     * @param int[] $conversationIds
     * @param int $adminUserId
     * @return int[]
     */
    public function filterListed(array $conversationIds, int $adminUserId): array;

    /**
     * Refuse a change to a conversation. Called before anything is written: before a message is
     * added and before a pending confirmation is claimed.
     *
     * @param int $conversationId
     * @param int $adminUserId
     * @return void
     * @throws ConversationNotWritableException when the conversation may not be changed
     */
    public function assertWritable(int $conversationId, int $adminUserId): void;
}
