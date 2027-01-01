<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Plugin\Inline;

use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Service\Inline\InlineToolSet;
use MagoAssistant\Mago\Service\Inline\InlineTurn;
use MagoAssistant\Mago\Service\Skills\Form\FieldAssist;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;

/**
 * During a field assist turn the registry offers the inline tool set only (InlineToolSet), both in
 * what the model is shown and in what a tool call can resolve to, so a call to any other tool is
 * answered "tool not found" instead of running. Outside such a turn nothing changes, and
 * field_assist does not exist.
 */
class RestrictToolsDuringInlineTurn
{
    public function __construct(
        private readonly InlineTurn $inlineTurn,
        private readonly InlineToolSet $inlineToolSet
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $result
     * @return array<int, array<string, mixed>>
     */
    public function afterGetToolDefinitions(ToolRegistry $subject, array $result, ?int $adminUserId = null): array
    {
        return $this->inlineTurn->isActive()
            ? $this->inlineToolSet->restrictDefinitions($result, $subject, $adminUserId)
            : $result;
    }

    /**
     * @param ToolInterface[] $result
     * @return ToolInterface[]
     */
    public function afterGetEnabledTools(ToolRegistry $subject, array $result, ?int $adminUserId = null): array
    {
        return $this->inlineTurn->isActive() ? $this->inlineToolSet->restrictTools($result) : $result;
    }

    public function afterGetTool(
        ToolRegistry $subject,
        ?ToolInterface $result,
        string $name,
        ?int $adminUserId = null
    ): ?ToolInterface {
        if (!$this->inlineTurn->isActive()) {
            return $result;
        }

        if ($name === FieldAssist::NAME) {
            return $this->inlineToolSet->canPropose($subject, $adminUserId) ? $this->inlineToolSet->getFieldAssist() : null;
        }

        return $this->inlineToolSet->isAllowed($name) ? $result : null;
    }
}
