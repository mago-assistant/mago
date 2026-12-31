<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

/**
 * Per-product values from an uploaded data file: which file, which column holds the SKU, which holds
 * the value, and the attribute it goes into. The model only names the columns; the values are read
 * from the file in PHP.
 */
final class FileValues
{
    private function __construct(
        public readonly int $fileId,
        public readonly string $skuColumn,
        public readonly string $valueColumn,
        public readonly string $attribute
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @throws BulkUpdateException
     */
    public static function fromArray(array $params): self
    {
        $values = new self(
            (int)($params['file_id'] ?? 0),
            trim((string)($params['sku_column'] ?? '')),
            trim((string)($params['value_column'] ?? '')),
            trim((string)($params['attribute'] ?? ''))
        );

        if ($values->fileId <= 0 || $values->skuColumn === '' || $values->valueColumn === '' || $values->attribute === '') {
            throw BulkUpdateException::because('values_from_file needs file_id, sku_column, value_column and attribute.');
        }

        return $values;
    }

    public function describe(): string
    {
        return sprintf('%s from data file #%d (column "%s")', $this->attribute, $this->fileId, $this->valueColumn);
    }

    /**
     * @return array{file_id: int, sku_column: string, value_column: string, attribute: string}
     */
    public function toArray(): array
    {
        return [
            'file_id' => $this->fileId,
            'sku_column' => $this->skuColumn,
            'value_column' => $this->valueColumn,
            'attribute' => $this->attribute,
        ];
    }
}
