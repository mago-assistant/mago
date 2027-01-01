<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Form\FieldAssist;

use MagoAssistant\Mago\Model\Form\PageContext;
use MagoAssistant\Mago\Service\Form\PageAccess;
use MagoAssistant\Mago\Service\Form\PageContextHolder;
use MagoAssistant\Mago\Service\Inline\FocusedField;
use MagoAssistant\Mago\Service\Inline\InlineRequestNormalizer;
use MagoAssistant\Mago\Service\Inline\InlineTurn;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\Form\PageForm\AbstractPageFormAction;

/**
 * Puts proposed field values in front of the administrator, next to the field they asked about.
 *
 * Read-only on purpose: it writes nothing, not even into the form. It checks the proposal against
 * the page context (ProposedChangeValidator) and hands the browser an inline_proposal directive,
 * which the field assist popover shows as old and new value with an Apply button. Apply stages the
 * values through form-bridge, the same path a confirmed write_fields takes, and the page's own Save
 * is still what persists anything. So the administrator's click on Apply is the confirmation, and
 * no confirmation card is needed.
 *
 * A proposal may touch more fields than the one the administrator clicked ("add 15% to the price
 * and the special price"): every field it touches is listed in the preview before Apply.
 */
class ProposeValuesAction extends AbstractPageFormAction
{
    public const DIRECTIVE_TYPE = 'inline_proposal';

    private const MAX_CHANGES = 20;
    private const NOTE_CAP = 300;

    public function __construct(
        PageContextHolder $pageContextHolder,
        PageAccess $pageAccess,
        private readonly InlineTurn $inlineTurn,
        private readonly ProposedChangeValidator $validator,
        private readonly RuleTreeProposal $ruleTreeProposal
    ) {
        parent::__construct($pageContextHolder, $pageAccess);
    }

    public function getName(): string
    {
        return 'propose_values';
    }

    public function getDescription(): string
    {
        return 'Show new values for one or more form fields as a preview the administrator can apply';
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * The condition trees are only offered on a price rule form, and only the ones that form has,
     * so every other form's prompt stays without their long description.
     */
    public function getParameterSchema(): array
    {
        return $this->getFieldParameterSchema() + $this->ruleTreeProposal->getParameterSchema($this->getPageContext());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getFieldParameterSchema(): array
    {
        return [
            'changes' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string'],
                        'value' => ['type' => 'string'],
                    ],
                    'required' => ['path', 'value'],
                ],
                'description' => 'The complete new value per field path. Select values as the option value, '
                    . 'multiselects as comma-separated option values, toggles as 1 or 0, dates as YYYY-MM-DD.',
            ],
            'note' => [
                'type' => 'string',
                'description' => 'One short sentence on where the value comes from, shown under the preview '
                    . '(for example "19.99 plus 15%" or "Based on the product name and description").',
            ],
        ];
    }

    public function execute(array $params, int $adminUserId): array
    {
        $focusedField = $this->inlineTurn->getFocusedField();
        if ($focusedField === null) {
            return ['error' => 'propose_values only works in a field assist turn.'];
        }

        $pageContext = $this->getPageContext();
        if ($pageContext === null) {
            return $this->noFormOpenResult();
        }

        $refusal = $this->findPageAccessRefusal($pageContext)
            ?? $this->findChangesRefusal($params, $pageContext)
            ?? $this->findRuleTreeRefusal($params, $pageContext, $adminUserId);
        if ($refusal !== null) {
            return $refusal;
        }

        $changes = $this->normalizeChanges($params['changes'] ?? null);
        $ruleTrees = $this->ruleTreeProposal->hasTrees($params)
            ? $this->ruleTreeProposal->toDirective($params, $pageContext, $adminUserId)
            : [];

        return [
            'proposed' => true,
            'status' => 'Shown to the administrator as a preview, not in the field until they use it.',
            // Repeated to the model so a follow-up ("shorter") refines this proposal, which is
            // not in the field and so not in the form it reads
            'proposed_changes' => array_map(
                static fn (array $change): array => [
                    'path' => $change['path'],
                    'value' => $change['value'],
                    'characters' => mb_strlen($change['value']),
                ],
                $changes
            ),
            'field_count' => count($changes),
            'proposed_rule_trees' => array_map(
                static fn (array $ruleTree): array => ['part' => $ruleTree['part'], 'description' => $ruleTree['description']],
                $ruleTrees
            ),
            'client_directive' => [
                'type' => self::DIRECTIVE_TYPE,
                'target' => $this->target($pageContext),
                'focused_path' => $focusedField->path,
                'note' => mb_substr(trim((string)($params['note'] ?? '')), 0, self::NOTE_CAP),
                'changes' => array_map(
                    fn (array $change): array => $this->toDirectiveChange($change, $pageContext, $focusedField),
                    $changes
                ),
                'rule_trees' => $ruleTrees,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>|null
     */
    private function findRuleTreeRefusal(array $params, PageContext $pageContext, int $adminUserId): ?array
    {
        $refusal = $this->ruleTreeProposal->findRefusal($params, $pageContext, $adminUserId);

        return $refusal === null ? null : ['error' => $refusal];
    }

    /**
     * Every change the model sent is either shown or refused: a change that is cut short or left out
     * would make the preview, and the model's own sentence about it, describe something else than
     * what Apply puts in the form.
     *
     * @param array<string, mixed> $params
     * @return array<string, string>|null
     */
    private function findChangesRefusal(array $params, PageContext $pageContext): ?array
    {
        $rawChanges = $params['changes'] ?? null;
        $changes = $this->normalizeChanges($rawChanges);
        if ($changes === [] && $this->malformedChangeRefusals($rawChanges) === [] && !$this->ruleTreeProposal->hasTrees($params)) {
            return ['error' => 'changes is required, with at least one {path, value} entry.'];
        }

        if (is_array($rawChanges) && count($rawChanges) > self::MAX_CHANGES) {
            return ['error' => sprintf(
                'A proposal holds at most %d changes, this one has %d. Propose the most important fields first.',
                self::MAX_CHANGES,
                count($rawChanges)
            )];
        }

        $refusals = array_merge(
            $this->malformedChangeRefusals($rawChanges),
            array_filter(array_map(
                fn (array $change): ?string => $this->findValueLengthRefusal($change)
                    ?? $this->validator->findRefusal($change, $pageContext),
                $changes
            ))
        );
        $refusals[] = $this->validator->findOtherValueRefusal(array_intersect_key(
            $params,
            array_flip([RuleTreeProposal::PARAM_CONDITIONS, RuleTreeProposal::PARAM_ACTIONS, 'note'])
        ));
        $refusals = array_filter($refusals);

        return $refusals === [] ? null : ['error' => implode(' ', $refusals)];
    }

    /**
     * @return string[]
     */
    private function malformedChangeRefusals(mixed $rawChanges): array
    {
        if (!is_array($rawChanges)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $change): string => is_array($change) && is_string($change['path'] ?? null)
                ? sprintf(
                    'The value for "%s" must be a single string; send a multiselect as comma-separated option values.',
                    $change['path']
                )
                : 'Every change needs a string path and a string value.',
            array_filter($rawChanges, fn (mixed $change): bool => !$this->isWellFormedChange($change))
        ));
    }

    private function isWellFormedChange(mixed $change): bool
    {
        return is_array($change) && is_string($change['path'] ?? null) && is_scalar($change['value'] ?? null);
    }

    /**
     * @param array{path: string, value: string} $change
     */
    private function findValueLengthRefusal(array $change): ?string
    {
        $length = mb_strlen($change['value']);

        return $length <= InlineRequestNormalizer::FULL_VALUE_CAP
            ? null
            : sprintf(
                'The value for "%s" has %d characters; field assist takes at most %d. Propose a shorter value, '
                    . 'or suggest the administrator asks in the chat.',
                $change['path'],
                $length,
                InlineRequestNormalizer::FULL_VALUE_CAP
            );
    }

    /**
     * Only called on changes findChangesRefusal() accepted, so nothing is cut or left out here.
     *
     * @return array<int, array{path: string, value: string}>
     */
    private function normalizeChanges(mixed $rawChanges): array
    {
        if (!is_array($rawChanges)) {
            return [];
        }

        return array_values(array_map(
            static fn (array $change): array => [
                'path' => $change['path'],
                'value' => is_bool($change['value']) ? ($change['value'] ? '1' : '0') : (string)$change['value'],
            ],
            array_filter($rawChanges, fn (mixed $change): bool => $this->isWellFormedChange($change))
        ));
    }

    /**
     * The form the proposal belongs to. is_new lets form-bridge accept it on a new, unsaved form,
     * whose empty entity id its target check otherwise never matches.
     *
     * @return array<string, mixed>
     */
    private function target(PageContext $pageContext): array
    {
        return [
            'namespace' => $pageContext->namespace,
            'entity_type' => $pageContext->entityType,
            'entity_id' => $pageContext->entityId,
            'store_id' => $pageContext->storeId ?? '',
            'is_new' => $pageContext->isNewEntity,
        ];
    }

    /**
     * The focused field's previous value is its full value; any other field only has the snapshot's
     * copy, which is cut at 500 characters. The browser shows the live value of a field anyway.
     *
     * @param array{path: string, value: string} $change
     * @return array<string, mixed>
     */
    private function toDirectiveChange(array $change, PageContext $pageContext, FocusedField $focusedField): array
    {
        $field = $this->validator->findField($pageContext, $change['path']) ?? [];

        return [
            'path' => $change['path'],
            'label' => (string)($field['label'] ?? ''),
            'type' => (string)($field['type'] ?? ''),
            'previous_value' => $change['path'] === $focusedField->path ? $focusedField->value : ($field['value'] ?? null),
            'value' => $change['value'],
            'clear_use_default' => (bool)($field['usesDefaultValue'] ?? false),
        ];
    }

    public function getInstructions(): string
    {
        return '';
    }

    public function getFieldClassification(): array
    {
        // client_directive must survive the filter: ChatService sends it to the browser and then
        // takes it out of what the model sees.
        return [
            'client_directive' => [PiiClass::PUBLIC],
            'proposed' => [PiiClass::PUBLIC],
            'status' => [PiiClass::PUBLIC],
            'field_count' => [PiiClass::PUBLIC],
            // The model wrote these values, so echoing them back tells it nothing it did not have
            'proposed_changes' => [PiiClass::PUBLIC],
            'path' => [PiiClass::PUBLIC],
            'value' => [PiiClass::PUBLIC],
            'characters' => [PiiClass::PUBLIC],
            'proposed_rule_trees' => [PiiClass::PUBLIC],
            'part' => [PiiClass::PUBLIC],
            'description' => [PiiClass::PUBLIC],
            'error' => [PiiClass::PUBLIC],
        ] + self::NO_FORM_CLASSIFICATION;
    }
}
