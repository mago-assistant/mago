<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Marketing\CouponManager;

use Magento\Framework\Exception\LocalizedException;

/**
 * A category or attribute lookup for a cart rule failed over REST, for example because the admin's
 * role lacks catalog access. The message carries the REST error, so the admin hears the real reason
 * instead of "it does not exist".
 */
class RuleTargetLookupException extends LocalizedException
{
}
