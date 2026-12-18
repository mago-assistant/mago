<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\DataFile;

/**
 * Reads a CSV export as spreadsheets write it: comma, semicolon or tab separated, quoted cells,
 * an optional byte order mark, and a header row with the column names.
 */
class CsvParser
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ROWS = 5000;
    public const MAX_COLUMNS = 50;

    private const DELIMITERS = [',', ';', "\t"];
    private const BOM = "\xEF\xBB\xBF";
    private const MAX_CELL_LENGTH = 1000;

    /**
     * @return array{columns: list<string>, rows: list<array<string, string>>}
     * @throws DataFileException
     */
    public function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw DataFileException::because(sprintf('The file is larger than %d MB.', self::MAX_BYTES / 1024 / 1024));
        }

        $content = $this->toUtf8(str_starts_with($content, self::BOM) ? substr($content, strlen(self::BOM)) : $content);
        $lines = $this->records($content, $this->delimiter($content));
        $columns = $this->columns(array_shift($lines) ?? []);
        $rows = array_values(array_filter(
            array_map(fn (array $cells): array => $this->row($columns, $cells), $lines),
            static fn (array $row): bool => implode('', $row) !== ''
        ));

        if ($rows === []) {
            throw DataFileException::because('The file has a header row but no data.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw DataFileException::because(sprintf('The file has more than %d rows.', self::MAX_ROWS));
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    private function toUtf8(string $content): string
    {
        return mb_check_encoding($content, 'UTF-8') ? $content : (string)mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    private function delimiter(string $content): string
    {
        $header = strtok($content, "\r\n") ?: '';
        $counts = array_map(static fn (string $delimiter): int => substr_count($header, $delimiter), self::DELIMITERS);

        return self::DELIMITERS[(int)array_search(max($counts), $counts, true)];
    }

    /**
     * @return list<list<string>>
     */
    private function records(string $content, string $delimiter): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw DataFileException::because('The file could not be read.');
        }
        fwrite($stream, $content);
        rewind($stream);

        $records = [];
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $records[] = array_map(static fn (?string $cell): string => trim((string)$cell), $cells);
        }
        fclose($stream);

        return $records;
    }

    /**
     * @param list<string> $header
     * @return list<string>
     * @throws DataFileException
     */
    private function columns(array $header): array
    {
        $columns = $header;
        while ($columns !== [] && end($columns) === '') {
            array_pop($columns);
        }
        if ($columns === []) {
            throw DataFileException::because('The first row must name the columns.');
        }
        if (in_array('', $columns, true)) {
            throw DataFileException::because('Every column in the first row needs a name.');
        }
        if (count($columns) > self::MAX_COLUMNS) {
            throw DataFileException::because(sprintf('The file has more than %d columns.', self::MAX_COLUMNS));
        }
        if (count(array_unique($columns)) !== count($columns)) {
            throw DataFileException::because('Two columns have the same name.');
        }

        return $columns;
    }

    /**
     * @param list<string> $columns
     * @param list<string> $cells
     * @return array<string, string>
     */
    private function row(array $columns, array $cells): array
    {
        return array_combine(
            $columns,
            array_map(
                static fn (int $index): string => mb_substr($cells[$index] ?? '', 0, self::MAX_CELL_LENGTH),
                array_keys($columns)
            )
        );
    }
}
