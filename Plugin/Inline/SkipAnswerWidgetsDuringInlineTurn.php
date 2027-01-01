<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Plugin\Inline;

use MagoAssistant\Mago\Api\Config\RepositoryInterface;
use MagoAssistant\Mago\Service\Inline\InlineTurn;

/**
 * The field assist popover shows plain text, never a stat card, chart or table, so a field assist
 * turn leaves the answer widget guide out of the prompt: fewer tokens on every inline question.
 */
class SkipAnswerWidgetsDuringInlineTurn
{
    public function __construct(
        private readonly InlineTurn $inlineTurn
    ) {
    }

    public function afterIsAnswerWidgetsEnabled(RepositoryInterface $subject, bool $result): bool
    {
        return $result && !$this->inlineTurn->isActive();
    }
}
