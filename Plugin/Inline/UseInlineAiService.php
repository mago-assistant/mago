<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Plugin\Inline;

use MagoAssistant\Mago\Api\Config\RepositoryInterface;
use MagoAssistant\Mago\Service\Inline\InlineAssistConfig;
use MagoAssistant\Mago\Service\Inline\InlineTurn;

/**
 * A field assist turn runs on the Field Assist AI service when one is picked, so a store can answer
 * these short questions with a faster, cheaper model than the chat. "Same as chat" (empty) leaves
 * the chat's own choice in place.
 */
class UseInlineAiService
{
    public function __construct(
        private readonly InlineTurn $inlineTurn,
        private readonly InlineAssistConfig $inlineAssistConfig
    ) {
    }

    public function afterGetAiServiceId(RepositoryInterface $subject, string $result): string
    {
        if (!$this->inlineTurn->isActive()) {
            return $result;
        }

        $inlineServiceId = $this->inlineAssistConfig->getAiServiceId();

        return $inlineServiceId === '' ? $result : $inlineServiceId;
    }
}
