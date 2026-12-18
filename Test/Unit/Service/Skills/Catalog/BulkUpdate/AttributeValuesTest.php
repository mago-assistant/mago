<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\AttributeValues;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateException;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAttributeCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AttributeValuesTest extends TestCase
{
    private AttributeValues $values;

    protected function setUp(): void
    {
        $this->values = new AttributeValues(new FakeAttributeCatalog());
    }

    #[Test]
    public function itTurnsOptionLabelsPricesAndDatesIntoWhatMagentoStores(): void
    {
        $normalised = $this->values->normalise([
            'status' => 'disabled',
            'color' => 'Red',
            'material' => 'Foam, Gel',
            'price' => '19.9',
            'special_from_date' => '2026-12-01T00:00:00',
            'meta_title' => 'Winter sale',
        ]);

        self::assertSame(
            [
                'status' => '2',
                'color' => '58',
                'material' => '10,11',
                'price' => '19.90',
                'special_from_date' => '2026-12-01',
                'meta_title' => 'Winter sale',
            ],
            $normalised
        );
    }

    #[Test]
    public function itAcceptsAnOptionIdAsItIs(): void
    {
        self::assertSame(['status' => '1'], $this->values->normalise(['status' => '1']));
    }

    #[Test]
    public function itClearsAnOptionalValueGivenAsEmpty(): void
    {
        self::assertSame(['special_price' => null], $this->values->normalise(['special_price' => '']));
    }

    /**
     * @param array<string, ?string> $values
     */
    #[Test]
    #[DataProvider('refusedValues')]
    public function itRefusesWhatCannotBeWrittenInBulk(array $values, string $reason): void
    {
        $this->expectException(BulkUpdateException::class);
        $this->expectExceptionMessage($reason);

        $this->values->normalise($values);
    }

    /**
     * @return array<string, array{array<string, ?string>, string}>
     */
    public static function refusedValues(): array
    {
        return [
            'unknown attribute' => [['colour' => 'Red'], 'There is no product attribute "colour"'],
            'url key' => [['url_key' => 'sale'], '"url_key" cannot be changed in bulk'],
            'media' => [['image' => '/a.jpg'], '"image" cannot be changed in bulk'],
            'unique attribute' => [['ean' => '123'], 'must be unique per product'],
            'unknown option' => [['color' => 'Purple'], '"Purple" is not an option of color'],
            'negative price' => [['price' => '-1'], 'price must be a number of zero or more'],
            'text as price' => [['cost' => 'cheap'], 'cost must be a number'],
            'invalid date' => [['special_from_date' => '1 December'], 'special_from_date must be a date as YYYY-MM-DD'],
            'clearing a required value' => [['price' => null], '"price" is required'],
            'too long text' => [['meta_title' => str_repeat('a', 256)], 'meta_title takes at most 255 characters'],
        ];
    }
}
