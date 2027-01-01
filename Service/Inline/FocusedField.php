<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Inline;

/**
 * The form field a field assist turn is about: the one the administrator clicked the Mago icon on.
 * Built by InlineRequestNormalizer from the page context the browser sent, so everything here has
 * already passed the same form policy and caps as the rest of that context.
 */
class FocusedField
{
    public const PROPOSAL_OPEN = 'open';
    public const PROPOSAL_APPLIED = 'applied';
    public const PROPOSAL_DISCARDED = 'discarded';
    public const PROPOSAL_STATES = [self::PROPOSAL_OPEN, self::PROPOSAL_APPLIED, self::PROPOSAL_DISCARDED];

    /**
     * @param array<int, array{value: mixed, label: string}>|null $options
     * @param array<string, scalar> $validation Magento's own validation rules of the field, by rule name
     * @param string $proposalState What became of the last proposal in this conversation: one of
     *     PROPOSAL_STATES, or an empty string when there was none
     */
    public function __construct(
        public readonly string $path,
        public readonly string $label,
        public readonly string $type,
        public readonly ?string $value,
        public readonly ?array $options,
        public readonly array $validation,
        public readonly bool $isRequired,
        public readonly bool $usesDefaultValue = false,
        public readonly string $proposalState = ''
    ) {
    }

    public function maxLength(): ?int
    {
        $limit = $this->validation['max_text_length'] ?? $this->validation['validate-length'] ?? null;

        return is_numeric($limit) && (int)$limit > 0 ? (int)$limit : null;
    }

    /**
     * What the model is told about the field, as a plain array ready for JSON
     *
     * @return array<string, mixed>
     */
    public function toPromptData(): array
    {
        return array_filter([
            'path' => $this->path,
            'label' => $this->label,
            'type' => $this->type,
            'current_value' => $this->value,
            'options' => $this->options,
            'validation' => $this->validation === [] ? null : $this->validation,
            'max_length' => $this->maxLength(),
            'recommended_length' => $this->validation['recommended_length'] ?? null,
            'required' => $this->isRequired ? true : null,
            'uses_default_value' => $this->usesDefaultValue ? true : null,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
