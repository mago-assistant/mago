<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Api\Job\Job;
use MagoAssistant\Mago\Model\Job\JobItemRepositoryInterface;

/**
 * The admin's own version of a text the AI proposed. It must follow the same rules as the AI's text,
 * so an edit cannot save something the job would have refused, and it still waits for approval.
 */
class ProposalEditor
{
    public function __construct(
        private readonly JobItemRepositoryInterface $items,
        private readonly TextGenerationStep $textGenerationStep
    ) {
    }

    /**
     * The field a proposal of this job may be edited in and its rules, or null when it has no written text
     */
    public function editableText(Job $job): ?EditableText
    {
        $definition = $job->definition['change'] ?? null;
        if ($job->type !== ProductUpdateJobHandler::TYPE || !is_array($definition) || !is_array($definition['generate_text'] ?? null)) {
            return null;
        }

        try {
            $change = ProductChange::fromParams($definition);
        } catch (BulkUpdateException) {
            return null;
        }
        if ($change->textGeneration === null) {
            return null;
        }

        try {
            return new EditableText($change->textGeneration->attribute, $this->textGenerationStep->rules($change->textGeneration, $change->storeId));
        } catch (BulkUpdateException) {
            return null;
        }
    }

    /**
     * @throws BulkUpdateException When the text breaks a rule of the job, or the change no longer waits
     */
    public function edit(Job $job, int $itemId, string $text, string $adminName): void
    {
        $editable = $this->editableText($job) ?? throw BulkUpdateException::because((string)__('This change has no text to edit.'));
        if (trim($text) === '') {
            throw BulkUpdateException::because((string)__('The text is empty. Write a text, or reject the change instead.'));
        }
        $violation = $editable->rules->violation($text, $editable->rules->language);
        if ($violation !== null) {
            throw BulkUpdateException::because((string)__('Not saved: %1', $violation));
        }

        $isRevised = $this->items->reviseProposal($job->id, $itemId, $editable->field, $text, (string)__('Edited by %1.', $adminName));
        if (!$isRevised) {
            throw BulkUpdateException::because((string)__('This change no longer waits for approval, so it cannot be edited.'));
        }
    }
}
