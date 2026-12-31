<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Automation;

/**
 * A kind of automation that can say, before it is approved, what its first run would do right now
 *
 * @api
 */
interface PreviewableAutomationInterface
{
    /**
     * One line for the confirmation card, e.g. "Right now this would add 3 and remove 269 products."
     *
     * @param array<string, mixed> $definition As normalised
     */
    public function preview(array $definition): string;
}
