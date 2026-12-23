<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Tool;

/**
 * Lets a helper deep inside a tool stop the call with a reason from ToolError. Any other exception
 * reaches the AI provider as a generic failure with a log reference.
 *
 * @api
 */
final class ToolErrorException extends \InvalidArgumentException
{
    public function __construct(public readonly ToolError $toolError)
    {
        parent::__construct($toolError->result()['error']);
    }
}
