<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Form\FieldAssist;

use MagoAssistant\Mago\Block\Adminhtml\ChatPanel;
use MagoAssistant\Mago\Model\Form\PageContext;
use MagoAssistant\Mago\Service\Form\BlockedFormFields;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;

/**
 * Why a proposed field value may not be put in front of the administrator, or null when it may.
 *
 * The same rules write_fields applies (the field is on the form, visible, enabled and not
 * write-blocked), plus the ones that only a preview makes cheap to check up front: a select or
 * multiselect value must be one of the field's options, a value carries no invisible control
 * character, and no privacy token is left that the vault could not turn back into a real value.
 * Rich text fields are refused too: the browser gives them no icon, and a proposal on another field
 * must not stage HTML into them either.
 */
class ProposedChangeValidator
{
    private const MULTI_VALUE_SEPARATOR = ',';
    private const DATE_TYPE = 'date';
    public const RICH_TEXT_TYPE = 'wysiwyg';
    private const ISO_DATE = '/^(\d{4})-(\d{2})-(\d{2})( \d{2}:\d{2}(:\d{2})?)?$/';

    public function __construct(
        private readonly BlockedFormFields $blockedFormFields,
        private readonly ToolCallGate $toolCallGate,
        private readonly PrivacyService $privacyService
    ) {
    }

    /**
     * @param array{path: string, value: string} $change
     */
    public function findRefusal(array $change, PageContext $pageContext): ?string
    {
        $field = $this->findField($pageContext, $change['path']);
        if ($field === null) {
            return sprintf('"%s" is not a field on this form. Use a path from the focused field or from page_form describe_form.', $change['path']);
        }

        return $this->findFieldRefusal($field, $pageContext)
            ?? $this->findOptionRefusal($field, $change['value'])
            ?? $this->findDateRefusal($field, $change['value'])
            ?? $this->findValueRefusal($change);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findField(PageContext $pageContext, string $path): ?array
    {
        $matches = array_filter($pageContext->fields, static fn (array $field): bool => $field['path'] === $path);

        return $matches === [] ? null : reset($matches);
    }

    /**
     * @param array<string, mixed> $field
     */
    private function findFieldRefusal(array $field, PageContext $pageContext): ?string
    {
        $path = (string)$field['path'];

        return match (true) {
            (bool)($field['hidden'] ?? false), (bool)($field['redacted'] ?? false) => sprintf('"%s" is a hidden or secret field and is never filled in by the assistant.', $path),
            (bool)($field['disabled'] ?? false) && !($field['usesDefaultValue'] ?? false) => sprintf('"%s" is disabled on this form.', $path),
            ($field['type'] ?? '') === self::RICH_TEXT_TYPE => sprintf('"%s" is a rich text field, which field assist does not fill in. The chat can write it.', $path),
            $this->blockedFormFields->isBlocked($pageContext->namespace, $path) => sprintf('Changing "%s" from the assistant is turned off. The administrator has to edit it on the page.', $path),
            default => null,
        };
    }

    /**
     * Only checked when the snapshot carries the field's full option list: a list cut at the cap
     * may lack the very option the model picked.
     *
     * @param array<string, mixed> $field
     */
    private function findOptionRefusal(array $field, string $value): ?string
    {
        $options = $field['options'] ?? null;
        if (!is_array($options) || $options === [] || count($options) >= ChatPanel::FORM_OPTION_CAP) {
            return null;
        }

        $allowed = array_map(static fn (array $option): string => (string)$option['value'], $options);
        $unknown = array_diff($this->selectedValues($value), $allowed);

        return $unknown === []
            ? null
            : sprintf(
                '"%s" is not an option of "%s". Use one of the option values: %s.',
                implode(self::MULTI_VALUE_SEPARATOR, $unknown),
                (string)$field['path'],
                implode(', ', $allowed)
            );
    }

    /**
     * Magento's date field reads its value as YYYY-MM-DD; any other order it reads anyway, wrongly
     * (24-12-2026 becomes 12/20/2024), so only that format may be proposed, and only for a day that
     * exists: 2026-02-30 is "Invalid date" to the field.
     *
     * @param array<string, mixed> $field
     */
    private function findDateRefusal(array $field, string $value): ?string
    {
        if (($field['type'] ?? '') !== self::DATE_TYPE || $value === '') {
            return null;
        }

        if (preg_match(self::ISO_DATE, $value, $parts) !== 1) {
            return sprintf('"%s" is a date field: propose the date as YYYY-MM-DD, not "%s".', (string)$field['path'], $value);
        }

        return checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
            ? null
            : sprintf('"%s" is not a day that exists. Propose a real date for "%s".', $value, (string)$field['path']);
    }

    /**
     * @return string[]
     */
    private function selectedValues(string $value): array
    {
        return array_values(array_filter(
            array_map('trim', explode(self::MULTI_VALUE_SEPARATOR, $value)),
            static fn (string $part): bool => $part !== ''
        ));
    }

    /**
     * The same two checks for the rest of a proposal (the condition trees and the note), which end
     * up on the form or in front of the administrator just like a field value.
     *
     * @param array<string, mixed> $values
     */
    public function findOtherValueRefusal(array $values): ?string
    {
        $path = $this->toolCallGate->findControlCharacter($values);
        if ($path !== null) {
            return sprintf('"%s" contains an invisible control character. Write the character out and propose it again.', $path);
        }

        if ($this->privacyService->containsToken($values)) {
            return 'The conditions or the note refer to a value masked for privacy. Ask the administrator to type it in themselves.';
        }

        return null;
    }

    /**
     * @param array{path: string, value: string} $change
     */
    private function findValueRefusal(array $change): ?string
    {
        if ($this->toolCallGate->findControlCharacter(['value' => $change['value']]) !== null) {
            return sprintf('The value for "%s" contains an invisible control character. Write the character out and propose it again.', $change['path']);
        }

        if ($this->privacyService->containsToken(['value' => $change['value']])) {
            return sprintf('The value for "%s" refers to a value masked for privacy. Ask the administrator to type it in themselves.', $change['path']);
        }

        return null;
    }
}
