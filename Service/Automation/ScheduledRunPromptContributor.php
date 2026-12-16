<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Automation;

use MagoAssistant\Mago\Api\Ai\PromptContributorInterface;

/**
 * Tells the model that a scheduled prompt runs unattended: it should only read data and give a
 * complete answer, because the answer is emailed and nobody can answer a question back.
 */
class ScheduledRunPromptContributor implements PromptContributorInterface
{
    public function __construct(
        private readonly ScheduledRunContext $context
    ) {
    }

    public function contribute(?int $conversationId, int $adminUserId): string
    {
        if (!$this->context->isActive()) {
            return '';
        }

        return 'This request is a scheduled automation: it runs unattended and the answer is emailed to the '
            . 'merchant. Only read data. Never propose a change, never ask a question back and never offer '
            . 'choices: answer completely with what you found, in a short report with the key figures first. '
            . 'If data is missing, say so in one sentence. Use tables for lists of products or numbers.';
    }
}
