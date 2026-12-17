<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

use MagoAssistant\Mago\Api\Automation\Automation;

/**
 * "Ask Mago about this" under an automation's answer: opens the run's conversation in the chat, so
 * the admin asks on with the report and everything Mago looked up for it as context. The
 * conversation belongs to the automation's owner and the chat loads no one else's, so only the
 * owner gets the button and the email link.
 */
final class FollowUp
{
    /** On the automation page's address: the conversation the chat opens on arrival */
    public const PARAM = 'follow_up';

    public static function canAsk(Automation $automation, int $adminUserId): bool
    {
        return $adminUserId > 0 && $automation->adminUserId === $adminUserId;
    }
}
