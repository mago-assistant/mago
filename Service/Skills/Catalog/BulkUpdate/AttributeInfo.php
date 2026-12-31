<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * What a bulk update needs to know about a product attribute to check a value for it
 */
final class AttributeInfo
{
    public const SCOPE_GLOBAL = 'global';
    public const SCOPE_WEBSITE = 'website';
    public const SCOPE_STORE = 'store';

    /**
     * @param array<string, string> $options option label (lower case) => option id
     * @param array<string, string> $optionLabels option id => option label as the admin wrote it
     */
    public function __construct(
        public readonly string $code,
        public readonly string $label,
        public readonly string $frontendInput,
        public readonly string $backendType,
        public readonly bool $isUnique,
        public readonly bool $isRequired,
        public readonly string $scope,
        public readonly array $options = [],
        public readonly array $optionLabels = []
    ) {
    }

    public function hasOptions(): bool
    {
        return in_array($this->frontendInput, ['select', 'multiselect', 'boolean'], true) || $this->options !== [];
    }
}
