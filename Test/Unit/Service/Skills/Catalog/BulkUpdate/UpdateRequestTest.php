<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\BulkUpdateException;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\CategoryChange;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\PriceAdjustment;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductChange;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * How a bulk update is read from the tool parameters: the selection, the change and their limits
 */
final class UpdateRequestTest extends TestCase
{
    #[Test]
    public function itReadsACombinedSelection(): void
    {
        $selection = ProductSelection::fromParams([
            'skus' => ['A', ' B ', 'A', ''],
            'category_ids' => ['12'],
            'attribute_filters' => [['attribute' => 'color', 'operator' => 'in', 'value' => 'Red,Black']],
            'max_qty' => 0,
            'top_sellers' => ['days' => 30, 'limit' => 20],
        ]);

        self::assertSame(
            [
                'skus' => ['A', 'B'],
                'category_ids' => [12],
                'attribute_filters' => [['attribute' => 'color', 'operator' => 'in', 'value' => ['Red', 'Black']]],
                'max_qty' => 0.0,
                'top_sellers' => ['days' => 30, 'limit' => 20, 'metric' => 'qty'],
            ],
            $selection->toArray()
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    #[Test]
    #[DataProvider('refusedSelections')]
    public function itRefusesASelectionThatIsMissingOrMalformed(array $params, string $reason): void
    {
        $this->expectException(BulkUpdateException::class);
        $this->expectExceptionMessage($reason);

        ProductSelection::fromParams($params);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedSelections(): array
    {
        return [
            'nothing selected' => [[], 'never covers the whole catalog'],
            'unknown operator' => [['attribute_filters' => [['attribute' => 'color', 'operator' => 'is']]], 'Unknown filter operator "is"'],
            'filter without value' => [['attribute_filters' => [['attribute' => 'color', 'operator' => 'eq']]], 'The "eq" filter needs a value'],
            'unknown stock status' => [['stock_status' => 'low'], 'stock_status must be'],
            'top sellers without limit' => [['top_sellers' => ['days' => 30]], 'top_sellers.limit must be between'],
        ];
    }

    #[Test]
    public function itRefusesAChangeThatChangesNothing(): void
    {
        $this->expectExceptionMessage('Say what to change');

        ProductChange::fromParams(['skus' => ['A']]);
    }

    #[Test]
    public function itRefusesAPriceThatIsBothSetAndAdjusted(): void
    {
        $this->expectExceptionMessage('special_price is both set and adjusted');

        ProductChange::fromParams([
            'set_values' => ['special_price' => '10'],
            'adjust_price' => ['attribute' => 'special_price', 'based_on' => 'price', 'percent' => -10],
        ]);
    }

    #[Test]
    public function itDescribesTheChangeInOneLine(): void
    {
        $change = ProductChange::fromParams([
            'set_values' => ['special_to_date' => '2026-12-14'],
            'adjust_price' => ['attribute' => 'special_price', 'based_on' => 'price', 'percent' => -10],
            'categories' => ['mode' => 'add', 'category_ids' => [12]],
        ]);

        self::assertSame('special_to_date = 2026-12-14; special_price = price -10%; categories: add 12', $change->describe());
    }

    #[Test]
    public function itWorksOutAPercentageOrAmountFromTheBasePriceAndNeverGoesBelowZero(): void
    {
        $discount = PriceAdjustment::fromArray(['attribute' => 'special_price', 'based_on' => 'price', 'percent' => -10]);
        $markup = PriceAdjustment::fromArray(['attribute' => 'price', 'based_on' => 'cost', 'amount' => -50]);

        self::assertSame('17.96', $discount->apply('19.95'));
        self::assertSame('0.00', $markup->apply('20'));
        self::assertNull($discount->apply(null));
    }

    #[Test]
    public function itRefusesAnAdjustmentWithBothPercentAndAmount(): void
    {
        $this->expectExceptionMessage('either percent or amount');

        PriceAdjustment::fromArray(['attribute' => 'price', 'percent' => 10, 'amount' => 1]);
    }

    #[Test]
    public function itAddsRemovesAndReplacesCategories(): void
    {
        $current = [3, 7];

        self::assertSame([3, 7, 12], CategoryChange::fromArray(['mode' => 'add', 'category_ids' => [12, 3]])->apply($current));
        self::assertSame([7], CategoryChange::fromArray(['mode' => 'remove', 'category_ids' => [3]])->apply($current));
        self::assertSame([12], CategoryChange::fromArray(['mode' => 'replace', 'category_ids' => [12]])->apply($current));
    }
}
