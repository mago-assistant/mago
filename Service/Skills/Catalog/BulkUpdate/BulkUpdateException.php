<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use Magento\Framework\Exception\LocalizedException;

/**
 * A bulk update that cannot be planned as asked. The message is written for the admin and the model.
 */
final class BulkUpdateException extends LocalizedException
{
    public static function because(string $reason): self
    {
        return new self(__('%1', $reason));
    }
}
