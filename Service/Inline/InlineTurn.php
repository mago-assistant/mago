<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Inline;

/**
 * Whether the current request is a field assist turn, and which field it is about. The Stream
 * controller starts it once from the request; the tool set, the prompt and the AI service read it
 * during the same request. Magento shares one instance per request, the same way PageContextHolder
 * relies on.
 */
class InlineTurn
{
    private ?FocusedField $focusedField = null;

    public function start(FocusedField $focusedField): void
    {
        $this->focusedField = $focusedField;
    }

    public function isActive(): bool
    {
        return $this->focusedField !== null;
    }

    public function getFocusedField(): ?FocusedField
    {
        return $this->focusedField;
    }
}
