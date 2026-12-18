<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\CustomerData;

use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * One customer attribute the store added, with how its value is read and how it may cross to the AI provider.
 */
final readonly class CustomAttribute
{
    /**
     * Free text can be filled in through any route, also by the customer, so it gets the token type that
     * never travels on into a write
     */
    private const TEXT_TOKEN = 'customertext';
    private const CONSTRAINED_TOKEN = 'attribute';

    /** Until the merchant chooses, nothing of an attribute reaches the AI provider */
    public const DEFAULT_CLASS = PiiClass::STRIP;

    /**
     * @param array<string, string> $options Option value => label
     * @param string $suggestedClass PiiClass shown to the merchant as a suggestion, never applied by itself
     * @param string $merchantClass The merchant's choice, '' for the default
     */
    public function __construct(
        public string $code,
        public string $label,
        public AttributeKind $kind,
        public array $options,
        public string $suggestedClass,
        private string $merchantClass = ''
    ) {
    }

    /**
     * The classes the merchant can choose. Free text may hold instructions aimed at the assistant, so it can
     * be masked but never made readable.
     *
     * @return list<string>
     */
    public function allowedClasses(): array
    {
        return $this->kind === AttributeKind::Text
            ? [PiiClass::TOKENISE, PiiClass::STRIP]
            : [PiiClass::PUBLIC, PiiClass::TOKENISE, PiiClass::STRIP];
    }

    /**
     * The merchant's choice when there is one and it is allowed, hidden otherwise
     */
    public function privacyClass(): string
    {
        return in_array($this->merchantClass, $this->allowedClasses(), true)
            ? $this->merchantClass
            : self::DEFAULT_CLASS;
    }

    /**
     * Whether customers can be searched by this attribute. Searching a masked Yes/No or option attribute for
     * each of its few values would read the masked value out per customer, so only a masked text or number,
     * which cannot be guessed, is searchable.
     */
    public function isSearchable(): bool
    {
        return match ($this->privacyClass()) {
            PiiClass::PUBLIC => true,
            PiiClass::TOKENISE => in_array($this->kind, [AttributeKind::Text, AttributeKind::Number], true),
            default => false,
        };
    }

    /**
     * @return array{0: string, 1?: string}
     */
    public function classificationRule(): array
    {
        $class = $this->privacyClass();
        if ($class !== PiiClass::TOKENISE) {
            return [$class];
        }

        return [$class, $this->kind === AttributeKind::Text ? self::TEXT_TOKEN : self::CONSTRAINED_TOKEN];
    }

    /**
     * The stored value as an admin reads it, or null when there is none or it is not what the attribute
     * can hold. A constrained attribute is public because it cannot carry free text, so a value that is
     * not a number or a known option is never passed on.
     */
    public function format(mixed $value): ?string
    {
        $value = match (true) {
            is_array($value) => implode(',', array_filter($value, is_scalar(...))),
            is_bool($value) => $value ? '1' : '0',
            default => (string)$value,
        };
        if ($value === '') {
            return null;
        }

        return match ($this->kind) {
            AttributeKind::Boolean => ['0' => 'No', '1' => 'Yes'][$value] ?? null,
            AttributeKind::Number => is_numeric($value) ? $this->withoutTrailingZeros($value) : null,
            AttributeKind::Option => $this->options[$value] ?? null,
            AttributeKind::Options => $this->optionLabels(explode(',', $value)),
            AttributeKind::Text => $value,
        };
    }

    /**
     * The condition that finds the customers holding this value, or null when the attribute cannot hold it.
     * Always the whole value: a partial match would let a masked value be guessed piece by piece.
     *
     * @param string $value As format() returns it, or an option's own value
     * @return array{field: string, value: string, condition_type: string}|null
     */
    public function searchFilter(string $value): ?array
    {
        $stored = match ($this->kind) {
            AttributeKind::Boolean => ['0' => '0', '1' => '1', 'no' => '0', 'yes' => '1', 'false' => '0', 'true' => '1',
                'nee' => '0', 'ja' => '1']
                [strtolower($value)] ?? null,
            AttributeKind::Number => is_numeric($value) ? $value : null,
            AttributeKind::Option, AttributeKind::Options => $this->optionValue($value),
            AttributeKind::Text => $value,
        };

        return $stored === null ? null : [
            'field' => $this->code,
            'value' => $stored,
            'condition_type' => $this->kind === AttributeKind::Options ? 'finset' : 'eq',
        ];
    }

    /**
     * A decimal comes out of the database as 2500.0000
     */
    private function withoutTrailingZeros(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    private function optionValue(string $labelOrValue): ?string
    {
        foreach ($this->options as $value => $label) {
            if (mb_strtolower(trim($label)) === mb_strtolower($labelOrValue)) {
                return (string)$value;
            }
        }

        return isset($this->options[$labelOrValue]) ? $labelOrValue : null;
    }

    /**
     * @param list<string> $values
     */
    private function optionLabels(array $values): ?string
    {
        $labels = array_intersect_key($this->options, array_flip(array_map(trim(...), $values)));

        return $labels === [] ? null : implode(', ', $labels);
    }
}
