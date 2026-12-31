<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\DataFile;

use Magento\Framework\Exception\LocalizedException;

/**
 * A data file that cannot be read or used. The message is written for the admin.
 */
final class DataFileException extends LocalizedException
{
    public static function because(string $reason): self
    {
        return new self(__('%1', $reason));
    }
}
