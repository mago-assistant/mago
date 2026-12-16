<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;

use Magento\Framework\Exception\LocalizedException;

/**
 * An automation that cannot be set up or run as asked. The message is written for the admin.
 */
final class AutomationException extends LocalizedException
{
    public static function because(string $reason): self
    {
        return new self(__('%1', $reason));
    }
}
