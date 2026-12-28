<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Guardrail;

/**
 * Whether a guardrail allows a write, and why not
 *
 * @api
 */
final readonly class GuardrailDecision
{
    private function __construct(
        public bool $allowed,
        public string $reason
    ) {
    }

    public static function allow(): self
    {
        return new self(true, '');
    }

    /**
     * @param string $reason Shown to the admin and the model, so they can revise the request. Name the rule,
     *     not personal data or secrets, for example "Your role may create discounts up to 30%."
     */
    public static function deny(string $reason): self
    {
        return new self(false, $reason);
    }
}
