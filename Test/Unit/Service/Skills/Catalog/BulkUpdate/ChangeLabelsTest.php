<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\BulkUpdate;

use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeDescriber;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ChangeLabels;
use MagoAssistant\Mago\Service\Skills\Catalog\BulkUpdate\ProductChange;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAttributeCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeCategoryNames;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChangeLabelsTest extends TestCase
{
    #[Test]
    public function aDecimalShowsAsAMerchantWritesItNotAsTheDatabaseStoresIt(): void
    {
        $labels = new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager());

        self::assertSame(
            ['21.50', '19.95', '12.00', '0.125', null],
            array_map(static fn (?string $value): ?string => $labels->value('cost', $value), ['21.500000', '19.95', '12', '0.125000', null])
        );
    }

    #[Test]
    public function theSummaryOfAChangeNamesAnOptionByItsLabelNotItsId(): void
    {
        $describer = new ChangeDescriber(new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager()));

        $summary = $describer->describe(ProductChange::fromParams(['set_values' => ['status' => '2']]));

        self::assertSame('Status = Disabled', $summary);
    }

    #[Test]
    public function aPriceChangeReadsAsWhatHappensToThePrice(): void
    {
        $describer = new ChangeDescriber(new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager()));

        self::assertSame(
            ['Price lowered by 10%', 'Price raised by 5.00', 'Special Price set to Price minus 20%'],
            [
                $describer->describe(ProductChange::fromParams(['adjust_price' => ['attribute' => 'price', 'percent' => -10]])),
                $describer->describe(ProductChange::fromParams(['adjust_price' => ['attribute' => 'price', 'amount' => 5]])),
                $describer->describe(ProductChange::fromParams(['adjust_price' => ['attribute' => 'special_price', 'based_on' => 'price', 'percent' => -20]])),
            ]
        );
    }

    #[Test]
    public function aGlobalAttributeDoesNotMentionStoreViewsWithTheirOwnValue(): void
    {
        $describer = new ChangeDescriber(new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager()));

        self::assertSame('Applies to: all store views', $describer->scope(ProductChange::fromParams(['set_values' => ['cost' => '5']])));
        self::assertSame(
            'Applies to: all store views, except those with their own value',
            $describer->scope(ProductChange::fromParams(['set_values' => ['status' => '2']]))
        );
    }

    #[Test]
    public function otherValuesStayAsTheyAre(): void
    {
        $labels = new ChangeLabels(new FakeAttributeCatalog(), new FakeCategoryNames(), new FakeStoreManager());

        self::assertSame('bag, everyday', $labels->value('meta_keyword', 'bag, everyday'));
    }
}
