<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Inline;

/**
 * A field assist request names a field the assistant may not work on: no form is open, the form is
 * denied, or the field is hidden, secret, disabled or not on the form. The message is shown to the
 * administrator as is.
 */
class InlineFieldUnavailableException extends \RuntimeException
{
}
