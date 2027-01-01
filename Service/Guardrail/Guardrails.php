<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Guardrail;

use MagoAssistant\Mago\Api\Guardrail\ActionContext;
use MagoAssistant\Mago\Api\Guardrail\GuardrailInterface;
use Psr\Log\LoggerInterface;

/**
 * Asks every registered guardrail about a write. With none registered every write is allowed, which is
 * what Mago did before guardrails existed.
 */
class Guardrails
{
    private const DENIED = 'A business rule does not allow this action.';
    private const UNCHECKED = 'A business rule for this action could not be checked, so it was blocked. Ask an '
        . 'administrator to look at the error log.';

    /**
     * @param GuardrailInterface[] $guardrails
     */
    public function __construct(
        private readonly array $guardrails = [],
        private readonly ?LoggerInterface $logger = null
    ) {
    }

    /**
     * Why the write is denied, or null when every guardrail allows it. Every guardrail is asked, so a denial
     * wins whatever the order of registration, and each distinct reason is given.
     */
    public function denialReason(ActionContext $context): ?string
    {
        $reasons = [];
        foreach ($this->guardrails as $name => $guardrail) {
            try {
                $decision = $guardrail->evaluate($context);
            } catch (\Throwable $throwable) {
                $this->logger?->error('Mago guardrail "' . $name . '" failed: ' . $throwable->getMessage(), [
                    'exception' => $throwable,
                ]);
                $reasons[] = self::UNCHECKED;
                continue;
            }
            if (!$decision->allowed) {
                $reasons[] = $decision->reason !== '' ? $decision->reason : self::DENIED;
            }
        }

        return $reasons === [] ? null : implode(' ', array_unique($reasons));
    }
}
