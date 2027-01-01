<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Form;

use MagoAssistant\Mago\Block\Adminhtml\ChatPanel;
use MagoAssistant\Mago\Model\Form\PageContext;

/**
 * Turns the page_context the browser posts alongside a chat message into a PageContext, or drops
 * it. form-bridge.js already caps field count, value length, option count and total byte size on
 * the client, but the payload crosses a trust boundary here: a forged request, a tampered browser
 * console, or a future bridge bug could all send something those caps do not cover. This is the
 * one place that re-applies the same limits (the constants ChatPanel already publishes to the
 * client) against data this side cannot assume is well-formed, and it never throws — malformed
 * input is silently dropped rather than failing the chat turn.
 *
 * FormPolicy is applied here too, before a single field is normalized: form-bridge.js already
 * refuses to snapshot a denied form, but a forged or tampered request bypasses that entirely, so
 * this is the check that actually keeps personal data out of the feature. isDenied() lets a
 * caller (Stream, Confirm) tell a denied form apart from a page that genuinely has none open.
 */
class PageContextNormalizer
{
    private const FIELD_TYPE_PASSWORD = 'password';

    /* What a long value is cut back to when the snapshot as a whole is over its byte cap */
    private const SHORTENED_VALUE_LENGTH = 500;

    private const LEGACY_VALUE_LENGTH = 500;

    private const SECRET_PATH_PATTERN = '/password|secret|token|api_key|apikey|private_key/i';

    private readonly \stdClass $unsupportedValue;

    public function __construct(
        private readonly FormPolicy $formPolicy
    ) {
        $this->unsupportedValue = new \stdClass();
    }

    public function normalize(mixed $rawPageContext): ?PageContext
    {
        if (!$this->isCandidatePayload($rawPageContext)) {
            return null;
        }

        $route = $this->toStringValue($rawPageContext['route'] ?? null);
        $namespace = $this->toStringValue($rawPageContext['namespace'] ?? null);
        $entityType = $this->toStringValue($rawPageContext['entityType'] ?? null);

        if ($route === '' || $namespace === '' || $entityType === '' || $this->formPolicy->isDenied($namespace, $route)) {
            return null;
        }

        $truncated = is_array($rawPageContext['truncated'] ?? null) ? $rawPageContext['truncated'] : [];
        $fields = $this->normalizeFields($rawPageContext['fields'] ?? null, ($truncated['values'] ?? false) === true);

        return new PageContext(
            route: $route,
            namespace: $namespace,
            entityType: $entityType,
            entityId: $this->toStringValue($rawPageContext['entityId'] ?? ''),
            isNewEntity: (bool)($rawPageContext['isNewEntity'] ?? false),
            storeId: $this->toNullableStringValue($rawPageContext['storeId'] ?? null),
            fields: $fields,
            fieldCount: count($fields),
            isFieldListTruncated: ($truncated['fields'] ?? false) === true
        );
    }

    /**
     * True when the raw payload reports a denied form - the one distinction Stream and Confirm
     * need beyond normalize()'s own null result, since a denied form and a page with no form open
     * both normalize to null but call for a different message to the administrator.
     *
     * form-bridge.js already applies FormPolicy itself and, on a denied form, sends nothing but
     * its own "denied" flag - no namespace, no route, nothing that would identify the form - so
     * that flag alone is trusted here for that ordinary, well-behaved case. A forged or tampered
     * request is the other case this checks: one that still carries a namespace and route (and,
     * unlike a genuine client, field data alongside them) is re-checked against FormPolicy
     * independently, the same way normalize() already does, rather than trusting a "denied" flag
     * that request never bothered to set.
     */
    public function isDenied(mixed $rawPageContext): bool
    {
        if (!$this->isObjectPayload($rawPageContext)) {
            return false;
        }

        if (($rawPageContext['denied'] ?? false) === true) {
            return true;
        }

        if (!$this->isCandidatePayload($rawPageContext)) {
            return false;
        }

        $route = $this->toStringValue($rawPageContext['route'] ?? null);
        $namespace = $this->toStringValue($rawPageContext['namespace'] ?? null);

        return $this->formPolicy->isDenied($namespace, $route);
    }

    private function isCandidatePayload(mixed $value): bool
    {
        return $this->isObjectPayload($value) && ($value['hasForm'] ?? false) === true;
    }

    private function isObjectPayload(mixed $value): bool
    {
        return is_array($value) && $value !== [] && !array_is_list($value);
    }

    private function toStringValue(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : '';
    }

    private function toNullableStringValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_scalar($value) ? (string)$value : null;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function normalizeFields(mixed $rawFields, bool $valuesTruncated): array
    {
        if (!is_array($rawFields)) {
            return [];
        }

        $fields = [];
        foreach ($rawFields as $rawField) {
            if (count($fields) >= ChatPanel::FORM_FIELD_CAP) {
                break;
            }

            $field = $this->normalizeField($rawField, $valuesTruncated);
            if ($field !== null) {
                $fields[] = $field;
            }
        }

        return $this->capToByteSize($fields);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function normalizeField(mixed $rawField, bool $valuesTruncated): ?array
    {
        if (!is_array($rawField)) {
            return null;
        }

        $path = $this->toStringValue($rawField['path'] ?? null);
        $type = $this->toStringValue($rawField['type'] ?? '');
        $value = $this->normalizeFieldValue($rawField['value'] ?? null);

        if ($path === '' || $value === $this->unsupportedValue) {
            return null;
        }

        if ($this->isSecretField($path, $type)) {
            return $this->redactedField($path, $type, $rawField);
        }

        $isHidden = (bool)($rawField['hidden'] ?? false);
        $capped = $isHidden ? null : $this->capValueLength($value);
        // The old bridge only flagged the snapshot. It cut strings at 500 UTF-16 code
        // units and left arrays (such as category IDs) intact.
        $legacyPrefix = $valuesTruncated && !isset($rawField['valueTruncated']) && is_string($capped)
            && is_string($rawField['value'] ?? null)
            && strlen(mb_convert_encoding($capped, 'UTF-16LE', 'UTF-8')) >= 2 * self::LEGACY_VALUE_LENGTH;

        return [
            'path' => $path,
            'label' => $this->toStringValue($rawField['label'] ?? ''),
            'type' => $type,
            // A hidden field's value is never served: describe_form does not list the field,
            // read_fields answers "not a field", write_fields refuses it. form-bridge.js already
            // sends null for it; this is the server's own check for a client that did not.
            'value' => $capped,
            // True when "value" is only the beginning of what the field holds, cut here or already
            // by the browser: read_fields says so and write_fields leaves such a field alone (#500)
            'valueTruncated' => !$isHidden
                && ($capped !== $value || $legacyPrefix || ($rawField['valueTruncated'] ?? false) === true),
            'options' => $this->normalizeOptions($rawField['options'] ?? null),
            'required' => (bool)($rawField['required'] ?? false),
            'disabled' => (bool)($rawField['disabled'] ?? false),
            'hidden' => $isHidden,
            'usesDefaultValue' => (bool)($rawField['usesDefaultValue'] ?? false),
        ];
    }

    /**
     * A secret is never carried, whatever the client sent: not to the model, not into the
     * conversation history, not to the provider. The field itself stays visible (path, label,
     * type) so it can still be described and written to. form-bridge.js redacts the same way
     * before sending; this is the server's own check for a client that did not.
     */
    private function isSecretField(string $path, string $type): bool
    {
        return $type === self::FIELD_TYPE_PASSWORD || preg_match(self::SECRET_PATH_PATTERN, $path) === 1;
    }

    /**
     * @param array<string,mixed> $rawField
     * @return array<string,mixed>
     */
    private function redactedField(string $path, string $type, array $rawField): array
    {
        return [
            'path' => $path,
            'label' => $this->toStringValue($rawField['label'] ?? ''),
            'type' => $type,
            'value' => null,
            'redacted' => true,
            'options' => null,
            'required' => (bool)($rawField['required'] ?? false),
            'disabled' => (bool)($rawField['disabled'] ?? false),
            'hidden' => (bool)($rawField['hidden'] ?? false),
            'usesDefaultValue' => (bool)($rawField['usesDefaultValue'] ?? false),
        ];
    }

    /**
     * A multi-value field (the product form's category_ids and website_ids, any multiselect) holds
     * a list of scalars; it is carried as the same comma-separated string write_fields accepts for
     * it, so the model reads and writes such a field in one format. Anything else that is not a
     * scalar (or null) is not a field value this feature understands, reported as the
     * unsupportedValue sentinel (never false, which an unchecked checkbox legitimately holds) so
     * the field is left out rather than carried with a value nobody can interpret.
     */
    private function normalizeFieldValue(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if (!is_array($value) || !array_is_list($value)) {
            return $this->unsupportedValue;
        }

        $scalars = array_filter($value, static fn (mixed $item): bool => is_scalar($item));
        if (count($scalars) !== count($value)) {
            return $this->unsupportedValue;
        }

        return implode(',', array_map(static fn (mixed $item): string => (string)$item, $scalars));
    }

    private function capValueLength(mixed $value): mixed
    {
        if (!is_string($value) || mb_strlen($value) <= ChatPanel::FORM_VALUE_LENGTH_CAP) {
            return $value;
        }

        return mb_substr($value, 0, ChatPanel::FORM_VALUE_LENGTH_CAP);
    }

    /**
     * @return array<int,array<string,mixed>>|null
     */
    private function normalizeOptions(mixed $rawOptions): ?array
    {
        if (!is_array($rawOptions)) {
            return null;
        }

        $options = [];
        foreach ($rawOptions as $rawOption) {
            if (count($options) >= ChatPanel::FORM_OPTION_CAP) {
                break;
            }

            if (!is_array($rawOption) || !isset($rawOption['value']) || !is_scalar($rawOption['value'])) {
                continue;
            }

            $options[] = [
                'value' => $rawOption['value'],
                'label' => $this->toStringValue($rawOption['label'] ?? ''),
            ];
        }

        return $options;
    }

    /**
     * Option lists are what make a snapshot large (a product form carries dozens of selects, some
     * with the full option cap each), while the field paths are what every page_form action needs.
     * So an over-sized snapshot first sheds option lists, largest first, and only drops whole
     * fields once none are left: dropping from the tail straight away silently loses whichever
     * fields happen to register last (category_ids on the product form), which then read as "not
     * a field on this form". In between it cuts long values, longest first, flagged as cut. Measured
     * unescaped, the way the browser measures it: escaped, a Cyrillic text counts three times over.
     *
     * @param array<int,array<string,mixed>> $fields
     * @return array<int,array<string,mixed>>
     */
    private function capToByteSize(array $fields): array
    {
        $size = $this->byteSize($fields);
        if ($size <= ChatPanel::FORM_BYTE_CAP) {
            return $fields;
        }

        // Rank once, then measure just the changes instead of re-encoding every field
        // after every cut. Keep the original field order for describe_form and reads.
        $options = [];
        $values = [];
        foreach ($fields as $index => $field) {
            if (!empty($field['options'])) {
                $options[$index] = count($field['options']);
            }
            $length = is_string($field['value']) ? mb_strlen($field['value']) : 0;
            if ($length > self::SHORTENED_VALUE_LENGTH) {
                $values[$index] = $length;
            }
        }

        arsort($options);
        foreach (array_keys($options) as $index) {
            $size -= $this->byteSize($fields[$index]['options']) - 2; // The empty list still takes two bytes.
            $fields[$index]['options'] = [];
            if ($size <= ChatPanel::FORM_BYTE_CAP) {
                return $fields;
            }
        }

        arsort($values);
        foreach (array_keys($values) as $index) {
            $size -= $this->byteSize($fields[$index]);
            $fields[$index]['value'] = mb_substr($fields[$index]['value'], 0, self::SHORTENED_VALUE_LENGTH);
            $fields[$index]['valueTruncated'] = true;
            $size += $this->byteSize($fields[$index]);
            if ($size <= ChatPanel::FORM_BYTE_CAP) {
                return $fields;
            }
        }

        while ($size > ChatPanel::FORM_BYTE_CAP && $fields !== []) {
            $size -= $this->byteSize(array_pop($fields)) + ($fields === [] ? 0 : 1);
        }

        return $fields;
    }

    /**
     * @param array<mixed> $data
     */
    private function byteSize(array $data): int
    {
        return strlen((string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
