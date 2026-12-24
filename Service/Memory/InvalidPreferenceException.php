<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Memory;

use Magento\Framework\Exception\LocalizedException;

/**
 * A preference memory does not hold, or a value out of its range; the message can be shown to the admin
 */
class InvalidPreferenceException extends LocalizedException
{
}
