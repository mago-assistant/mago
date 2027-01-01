<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Inline;

use MagoAssistant\Mago\Model\Form\PageContext;
use MagoAssistant\Mago\Service\Skills\Form\FieldAssist\ProposedChangeValidator;

/**
 * Turns the "inline" part of a chat request into the FocusedField of a field assist turn.
 *
 * The field itself is looked up in the page context, which PageContextNormalizer already checked
 * against FormPolicy and the snapshot caps, so a field the snapshot left out or redacted can never
 * become the subject of a turn. Two things come from the inline payload only: the field's full
 * value (the snapshot cuts every value at 500 characters, too short to rewrite a description) and
 * the field's validation rules. Both are client input, so both are bounded here. A value over the
 * cap is refused rather than cut: the model would rewrite the part it saw as "the complete new
 * value", and applying that would drop the rest of the field.
 */
class InlineRequestNormalizer
{
    public const FULL_VALUE_CAP = 20000;

    private const MAX_VALIDATION_RULES = 20;
    private const VALIDATION_RULE_PATTERN = '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/';
    private const VALIDATION_VALUE_CAP = 100;

    /**
     * @throws InlineFieldUnavailableException
     */
    public function normalize(mixed $rawInline, ?PageContext $pageContext): FocusedField
    {
        if (!is_array($rawInline) || !is_string($rawInline['path'] ?? null) || $rawInline['path'] === '') {
            throw new InlineFieldUnavailableException('Field assist needs the field you clicked on. Click the field and try again.');
        }

        if ($pageContext === null) {
            throw new InlineFieldUnavailableException('Field assist only works on a form the assistant may read.');
        }

        $field = $this->assistableField($this->findField($pageContext, $rawInline['path']));

        return new FocusedField(
            path: (string)$field['path'],
            label: (string)($field['label'] ?? ''),
            type: (string)($field['type'] ?? ''),
            value: $this->boundedValue($this->fullValue($rawInline['value'] ?? null, $field['value'] ?? null)),
            options: is_array($field['options'] ?? null) && $field['options'] !== [] ? $field['options'] : null,
            validation: $this->validationRules($rawInline['validation'] ?? null),
            isRequired: (bool)($field['required'] ?? false),
            usesDefaultValue: (bool)($field['usesDefaultValue'] ?? false),
            proposalState: $this->proposalState($rawInline['proposal_state'] ?? null)
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findField(PageContext $pageContext, string $path): ?array
    {
        $matches = array_filter($pageContext->fields, static fn (array $field): bool => $field['path'] === $path);

        return $matches === [] ? null : reset($matches);
    }

    /**
     * @param array<string, mixed>|null $field
     * @return array<string, mixed>
     * @throws InlineFieldUnavailableException
     */
    private function assistableField(?array $field): array
    {
        if ($field === null) {
            throw new InlineFieldUnavailableException('That field is not one the assistant can see on this form.');
        }

        if (($field['hidden'] ?? false) || ($field['redacted'] ?? false)) {
            throw new InlineFieldUnavailableException('The assistant does not work on hidden or secret fields.');
        }

        if (($field['type'] ?? '') === ProposedChangeValidator::RICH_TEXT_TYPE) {
            throw new InlineFieldUnavailableException('Field assist does not work on rich text fields yet. Ask in the chat instead.');
        }

        // A store view field that follows the default value is disabled only until "Use Default
        // Value" is unticked, which applying a proposal does
        if (($field['disabled'] ?? false) && !($field['usesDefaultValue'] ?? false)) {
            throw new InlineFieldUnavailableException('That field is disabled on this form.');
        }

        return $field;
    }

    /**
     * The untruncated value the browser sent for the focused field, or the snapshot's own copy when
     * it sent none. Lists arrive as the comma-separated string the snapshot also uses.
     */
    private function fullValue(mixed $sentValue, mixed $snapshotValue): ?string
    {
        $value = $sentValue ?? $snapshotValue;
        if (is_array($value) && array_is_list($value)) {
            $value = implode(',', array_filter($value, 'is_scalar'));
        }
        if ($value === null || !is_scalar($value)) {
            return null;
        }

        return is_bool($value) ? ($value ? '1' : '0') : (string)$value;
    }

    /**
     * @throws InlineFieldUnavailableException
     */
    private function boundedValue(?string $value): ?string
    {
        if ($value !== null && mb_strlen($value) > self::FULL_VALUE_CAP) {
            throw new InlineFieldUnavailableException(sprintf(
                'This field holds more than %d characters, too long for field assist. Ask in the chat instead.',
                self::FULL_VALUE_CAP
            ));
        }

        return $value;
    }

    private function proposalState(mixed $rawState): string
    {
        return is_string($rawState) && in_array($rawState, FocusedField::PROPOSAL_STATES, true) ? $rawState : '';
    }

    /**
     * @return array<string, scalar>
     */
    private function validationRules(mixed $rawRules): array
    {
        if (!is_array($rawRules) || array_is_list($rawRules)) {
            return [];
        }

        $rules = array_filter(
            $rawRules,
            static fn (mixed $value, mixed $name): bool => is_string($name)
                && preg_match(self::VALIDATION_RULE_PATTERN, $name) === 1
                && is_scalar($value)
                && $value !== false,
            ARRAY_FILTER_USE_BOTH
        );

        return array_map(
            static fn (mixed $value): mixed => is_string($value) ? mb_substr($value, 0, self::VALIDATION_VALUE_CAP) : $value,
            array_slice($rules, 0, self::MAX_VALIDATION_RULES, true)
        );
    }
}
