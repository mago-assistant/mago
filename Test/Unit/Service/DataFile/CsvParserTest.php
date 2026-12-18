<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\DataFile;

use MagoAssistant\Mago\Service\DataFile\CsvParser;
use MagoAssistant\Mago\Service\DataFile\DataFileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CsvParserTest extends TestCase
{
    #[Test]
    public function itReadsACommaSeparatedFileWithAHeaderRow(): void
    {
        $parsed = (new CsvParser())->parse("SKU,Cost\n24-MB01,12.50\n\"24-MB04\",\"9.95\"\n");

        self::assertSame(['SKU', 'Cost'], $parsed['columns']);
        self::assertSame([['SKU' => '24-MB01', 'Cost' => '12.50'], ['SKU' => '24-MB04', 'Cost' => '9.95']], $parsed['rows']);
    }

    #[Test]
    public function itDetectsASemicolonSeparatedExcelExportWithAByteOrderMark(): void
    {
        $parsed = (new CsvParser())->parse("\xEF\xBB\xBFArtikel;Inkoopprijs\r\nAB-1;12,50\r\n");

        self::assertSame(['Artikel', 'Inkoopprijs'], $parsed['columns']);
        self::assertSame([['Artikel' => 'AB-1', 'Inkoopprijs' => '12,50']], $parsed['rows']);
    }

    #[Test]
    public function itReadsATabSeparatedFileAndSkipsEmptyLines(): void
    {
        $parsed = (new CsvParser())->parse("sku\tqty\nA\t1\n\t\nB\t2\n");

        self::assertSame([['sku' => 'A', 'qty' => '1'], ['sku' => 'B', 'qty' => '2']], $parsed['rows']);
    }

    #[Test]
    public function itFillsMissingCellsWithEmptyText(): void
    {
        $parsed = (new CsvParser())->parse("sku,cost,name\nA,1\n");

        self::assertSame([['sku' => 'A', 'cost' => '1', 'name' => '']], $parsed['rows']);
    }

    #[Test]
    public function itConvertsAWindowsEncodedFileToUtf8(): void
    {
        $parsed = (new CsvParser())->parse("sku,name\nA,Caf\xE9\n");

        self::assertSame('Café', $parsed['rows'][0]['name']);
    }

    #[Test]
    #[DataProvider('unreadableFiles')]
    public function itRefusesAFileItCannotUse(string $content, string $reason): void
    {
        $this->expectException(DataFileException::class);
        $this->expectExceptionMessage($reason);

        (new CsvParser())->parse($content);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unreadableFiles(): array
    {
        return [
            'only a header' => ["sku,cost\n", 'no data'],
            'unnamed column' => ["sku,,cost\nA,1,2\n", 'Every column in the first row needs a name'],
            'duplicate column' => ["sku,sku\nA,B\n", 'Two columns have the same name'],
            'too large' => [str_repeat('a', CsvParser::MAX_BYTES + 1), 'larger than 2 MB'],
        ];
    }
}
