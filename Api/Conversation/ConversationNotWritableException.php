<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Conversation;

/**
 * Thrown by a ConversationPolicyInterface when a conversation may be read but not changed: no
 * message may be added to it and no pending confirmation may be answered. The message is written
 * for the administrator and is shown as is, so keep it short and free of internal detail.
 *
 * @api
 */
class ConversationNotWritableException extends \RuntimeException
{
}
