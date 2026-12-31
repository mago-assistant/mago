<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Automation\Automations;

use MagoAssistant\Mago\Service\Automation\Handler\ScheduledPromptHandler;

class ScheduledQuestionKind implements AutomationKindInterface
{
    public function getType(): string
    {
        return ScheduledPromptHandler::TYPE;
    }

    public function getActionName(): string
    {
        return 'create_scheduled_question';
    }

    public function getDescription(): string
    {
        return 'Have Mago answer a question on a schedule and send the answer, e.g. a daily sales briefing. Runs at most once an hour; '
            . 'to hear quickly when something happens, use a health check or product watch';
    }

    public function getParameterSchema(): array
    {
        return ['prompt' => ['type' => 'string', 'description' => 'The question Mago asks itself every run, self-contained']];
    }

    public function getSafetyLine(int $maxChangesPerRun, array $params): string
    {
        return 'It only reads data and never changes anything. Each run uses AI credits, as much as asking Mago the '
            . 'same question in the chat. Customer data in the email is shown only to admin users allowed to see '
            . 'customers; anyone else reads [hidden].';
    }
}
