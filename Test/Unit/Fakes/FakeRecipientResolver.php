<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Service\Automation\Notification\Recipient;
use MagoAssistant\Mago\Service\Automation\Notification\RecipientResolverInterface;

final class FakeRecipientResolver implements RecipientResolverInterface
{
    /**
     * @param list<Recipient> $recipients
     */
    public function __construct(
        private readonly array $recipients
    ) {
    }

    public function emailRecipients(Automation $automation): array
    {
        return $this->recipients;
    }
}
