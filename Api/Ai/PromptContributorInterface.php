<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Ai;

/**
 * Adds instructions to the system prompt of one request, for example the instructions of the
 * project a conversation belongs to.
 *
 * Register an implementation in di.xml on MagoAssistant\Mago\Model\Ai\CompositePromptContributor:
 *
 *     <argument name="contributors" xsi:type="array">
 *         <item name="my_module" xsi:type="object">Vendor\Module\Model\MyPromptContribution</item>
 *     </argument>
 *
 * What a contributor returns goes after everything Mago puts in the prompt, under its own heading,
 * so the stable start of the prompt is untouched and a provider can keep caching it. It is passed
 * through the same privacy scrub as the rest of the conversation. It is asked on every turn, so
 * keep it cheap and deterministic: a changing text defeats prompt caching from that point on.
 *
 * It is only asked for a request made by an administrator. A headless call without an admin user
 * (a workflow action, for example) gets no contributions.
 *
 * @api
 */
interface PromptContributorInterface
{
    /**
     * @param int|null $conversationId null when the request belongs to no stored conversation
     * @param int $adminUserId
     * @return string plain text, or an empty string to add nothing
     */
    public function contribute(?int $conversationId, int $adminUserId): string;
}
