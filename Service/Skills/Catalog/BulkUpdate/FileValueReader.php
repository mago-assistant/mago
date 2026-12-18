<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Service\DataFile\DataFileRepositoryInterface;

/**
 * Reads the per-product values of a bulk update from the admin's data file and checks each one as
 * Magento would store it. A row without a value is left out; a value that is not valid stops the
 * whole update, since it usually means the wrong column was picked.
 */
class FileValueReader
{
    private const MAX_EXAMPLES = 5;

    public function __construct(
        private readonly DataFileRepositoryInterface $dataFiles,
        private readonly AttributeValues $attributeValues
    ) {
    }

    /**
     * @return array{values: array<string, ?string>, empty_rows: int, file_name: string} SKU => checked value
     * @throws BulkUpdateException
     */
    public function read(FileValues $spec, int $adminUserId): array
    {
        $file = $this->dataFiles->getForAdmin($spec->fileId, $adminUserId)
            ?? throw BulkUpdateException::because(sprintf(
                'Data file #%d does not exist or was attached by someone else. Files are kept for a week.',
                $spec->fileId
            ));
        foreach ([$spec->skuColumn, $spec->valueColumn] as $column) {
            if (!$file->hasColumn($column)) {
                throw BulkUpdateException::because(sprintf(
                    'Data file #%d has no column "%s". Columns: %s.',
                    $file->id,
                    $column,
                    implode(', ', $file->columns)
                ));
            }
        }
        $this->attributeValues->attribute($spec->attribute);

        $values = [];
        $errors = [];
        $emptyRows = 0;
        foreach ($file->rows as $row) {
            $sku = trim($row[$spec->skuColumn] ?? '');
            $raw = trim($row[$spec->valueColumn] ?? '');
            if ($sku === '' || $raw === '') {
                $emptyRows++;
                continue;
            }
            try {
                $values[$sku] = $this->attributeValues->normalise([$spec->attribute => $this->decimalPoint($raw)])[$spec->attribute];
            } catch (BulkUpdateException $exception) {
                $errors[] = $sku . ': ' . $exception->getMessage();
            }
        }

        if ($errors !== []) {
            throw BulkUpdateException::because(sprintf(
                '%d rows have a value that cannot be used for %s, e.g. %s',
                count($errors),
                $spec->attribute,
                implode(' ', array_slice($errors, 0, self::MAX_EXAMPLES))
            ));
        }

        return ['values' => $values, 'empty_rows' => $emptyRows, 'file_name' => $file->fileName];
    }

    /**
     * "12,50" is how a Dutch or German spreadsheet writes 12.50
     */
    private function decimalPoint(string $value): string
    {
        return preg_match('/^-?\d+,\d{1,4}$/', $value) === 1 ? str_replace(',', '.', $value) : $value;
    }
}
