<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

/**
 * Someone an automation emails. Customer data in the message is only shown to an admin user whose
 * role may see customers; anyone else reads "[hidden]" in its place.
 */
final class Recipient
{
    public function __construct(
        public readonly string $email,
        public readonly string $name,
        public readonly bool $maySeeCustomerData,
        public readonly ?int $adminUserId = null
    ) {
    }
}
