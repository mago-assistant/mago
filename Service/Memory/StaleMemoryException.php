<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Memory;

use Magento\Framework\Exception\LocalizedException;

/**
 * A save card or My Memory page was shown before the admin's memory last changed; the message can be shown
 */
class StaleMemoryException extends LocalizedException
{
}
