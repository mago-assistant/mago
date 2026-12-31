<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation\Notification;

use MagoAssistant\Mago\Api\Automation\Automation;

interface RecipientResolverInterface
{
    /**
     * @return list<Recipient>
     */
    public function emailRecipients(Automation $automation): array;
}
