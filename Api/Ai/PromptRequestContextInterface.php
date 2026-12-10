<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Ai;

/**
 * Extra data the browser sent with the current message, for a PromptContributorInterface (or anything
 * else that runs during the request) to read.
 *
 * The chat's JavaScript host supplies it with the createChat option requestContext, as an object with one
 * key per module: {myModule: {projectId: 5}}. A module reads only its own key, so nobody has to change an
 * interface to add an input, and two modules never collide.
 *
 * Everything in here came from the client. It has been cut to a safe shape (see PromptRequestContext) but
 * it is still untrusted: check that the administrator may use an id before acting on it.
 *
 * @api
 */
interface PromptRequestContextInterface
{
    /**
     * @param string $namespace the key the sending module used
     * @return array<string, mixed> what was sent under that key, or an empty array
     */
    public function get(string $namespace): array;
}
