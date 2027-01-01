<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Plugin\Inline;

use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Service\Inline\InlineTurn;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;

/**
 * A field assist turn never writes: the model only sees read actions, and a write it sends anyway
 * is refused here, before a confirmation card could be built for a popover that cannot show one.
 * The refusal points the model at field_assist, which is how a value reaches the form in this turn.
 */
class RefuseWritesDuringInlineTurn
{
    public function __construct(
        private readonly InlineTurn $inlineTurn
    ) {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function afterDenialReason(
        ToolCallGate $subject,
        ?string $result,
        ToolInterface $tool,
        array $input,
        ?int $adminUserId = null
    ): ?string {
        if ($result !== null || !$this->inlineTurn->isActive() || $tool->isReadOnlyAction($input)) {
            return $result;
        }

        return 'Field assist does not write directly. Propose the value with field_assist propose_values; '
            . 'the administrator applies it from the preview.';
    }
}
