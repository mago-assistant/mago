<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use MagoAssistant\Mago\Api\Guardrail\ActionContext;
use MagoAssistant\Mago\Api\Guardrail\GuardrailDecision;
use MagoAssistant\Mago\Api\Guardrail\GuardrailInterface;

/**
 * Decides with a closure that a test can swap, and remembers what it was asked
 */
final class FakeGuardrail implements GuardrailInterface
{
    /** @var list<ActionContext> */
    public array $asked = [];

    /**
     * @param \Closure(ActionContext): GuardrailDecision $decide
     */
    public function __construct(public \Closure $decide)
    {
    }

    public static function allowing(): self
    {
        return new self(static fn (): GuardrailDecision => GuardrailDecision::allow());
    }

    public static function denying(string $reason): self
    {
        return new self(static fn (): GuardrailDecision => GuardrailDecision::deny($reason));
    }

    public function evaluate(ActionContext $context): GuardrailDecision
    {
        $this->asked[] = $context;

        return ($this->decide)($context);
    }
}
