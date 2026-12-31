<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

final class AttributeFilter
{
    public const OPERATORS = ['eq', 'neq', 'in', 'nin', 'like', 'gt', 'lt', 'gteq', 'lteq', 'null', 'notnull'];

    /**
     * @param string|list<string>|null $value
     */
    private function __construct(
        public readonly string $attributeCode,
        public readonly string $operator,
        public readonly string|array|null $value
    ) {
    }

    /**
     * @param array<string, mixed> $filter
     * @throws BulkUpdateException
     */
    public static function fromArray(array $filter): self
    {
        $code = trim((string)($filter['attribute'] ?? ''));
        $operator = (string)($filter['operator'] ?? 'eq');
        if ($code === '') {
            throw BulkUpdateException::because('Every attribute filter needs an attribute code.');
        }
        if (!in_array($operator, self::OPERATORS, true)) {
            throw BulkUpdateException::because(sprintf(
                'Unknown filter operator "%s". Use one of: %s.',
                $operator,
                implode(', ', self::OPERATORS)
            ));
        }

        return new self($code, $operator, self::value($operator, $filter['value'] ?? null));
    }

    /**
     * @return string|list<string>|null
     * @throws BulkUpdateException
     */
    private static function value(string $operator, mixed $value): string|array|null
    {
        if (in_array($operator, ['null', 'notnull'], true)) {
            return null;
        }
        if (in_array($operator, ['in', 'nin'], true)) {
            return array_values(array_map('strval', is_array($value) ? $value : explode(',', (string)$value)));
        }
        if (!is_scalar($value) || (string)$value === '') {
            throw BulkUpdateException::because(sprintf('The "%s" filter needs a value.', $operator));
        }

        return (string)$value;
    }

    /**
     * @return array{attribute: string, operator: string, value: string|list<string>|null}
     */
    public function toArray(): array
    {
        return ['attribute' => $this->attributeCode, 'operator' => $this->operator, 'value' => $this->value];
    }
}
