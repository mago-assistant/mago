<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\DataFile;

/**
 * A spreadsheet an admin uploaded to the chat. Only its name, columns and row count are shown to the
 * AI provider; the rows stay in Magento and are read by PHP.
 */
final class DataFile
{
    /**
     * @param list<string> $columns
     * @param list<array<string, string>> $rows column name => cell
     */
    public function __construct(
        public readonly int $id,
        public readonly int $adminUserId,
        public readonly string $fileName,
        public readonly array $columns,
        public readonly array $rows
    ) {
    }

    public function hasColumn(string $column): bool
    {
        return in_array($column, $this->columns, true);
    }

    /**
     * What the model is told about the file
     */
    public function reference(): string
    {
        return sprintf(
            count($this->rows) === 1 ? '[Data file #%d "%s": %d row; columns: %s]' : '[Data file #%d "%s": %d rows; columns: %s]',
            $this->id,
            $this->fileName,
            count($this->rows),
            implode(', ', $this->columns)
        );
    }
}
