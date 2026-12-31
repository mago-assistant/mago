<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Automation\Handler;

use MagoAssistant\Mago\Service\Automation\Handler\ProductTable;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductCatalog;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProductTableTest extends TestCase
{
    private ProductTable $table;

    protected function setUp(): void
    {
        $catalog = (new FakeProductCatalog())
            ->withProduct(10, 'MP09', ['visibility' => '4'])
            ->withProduct(11, 'MP09-32-Black', ['visibility' => '1'])
            ->withProduct(12, 'MP09-33-Black', ['visibility' => '1'])
            ->withProduct(20, '24-MB01', ['visibility' => '4'])
            ->withParent(11, 10)
            ->withParent(12, 10);
        $this->table = new ProductTable($catalog);
    }

    #[Test]
    public function itListsSizesAndColoursUnderTheirProduct(): void
    {
        $markdown = $this->table->markdown([11, 12, 20]);

        self::assertStringContainsString('"sku":"MP09","name":"Product MP09 (2 sizes and colours)"', $markdown);
        self::assertStringContainsString('"sku":"24-MB01","name":"Product 24-MB01"', $markdown);
        self::assertStringNotContainsString('MP09-32-Black', $markdown);
    }

    #[Test]
    public function itOnlyLooksUpTheProductsItShowsInALongList(): void
    {
        $catalog = new FakeProductCatalog();
        foreach (range(1, 500) as $productId) {
            $catalog->withProduct($productId, 'SKU-' . $productId);
        }
        $table = new ProductTable($catalog);

        $count = $table->count(range(1, 500));
        $markdown = $table->markdown(range(1, 500));

        self::assertSame('500 products', $count);
        self::assertStringContainsString('And 480 more.', $markdown);
        self::assertCount(ProductTable::MAX_ROWS, $catalog->labelLookups());
    }

    #[Test]
    public function itCountsProductsAsAShopperSeesThem(): void
    {
        self::assertSame('1 product (2 including its sizes and colours)', $this->table->count([11, 12]));
        self::assertSame('MP09 Product MP09 (2 sizes and colours), 24-MB01 Product 24-MB01', $this->table->names([11, 12, 20]));
    }
}
