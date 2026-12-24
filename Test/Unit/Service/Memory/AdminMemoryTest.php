<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Memory;

use MagoAssistant\Mago\Service\Memory\AdminMemory;
use MagoAssistant\Mago\Service\Memory\InvalidPreferenceException;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminMemory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AdminMemoryTest extends TestCase
{
    private const ADMIN = 3;
    private const OTHER_ADMIN = 4;

    #[Test]
    public function aSavedValueFillsOnlyTheReportInputTheRequestLeftOut(): void
    {
        $memory = (new FakeAdminMemory())->withSaved(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD, 20);

        self::assertSame(
            ['action' => 'low_stock', 'threshold' => 20],
            $memory->fillDefaults('product_data', ['action' => 'low_stock'], self::ADMIN)
        );
        self::assertSame(
            ['action' => 'low_stock', 'threshold' => 50],
            $memory->fillDefaults('product_data', ['action' => 'low_stock', 'threshold' => 50], self::ADMIN),
            'A threshold the admin named wins, and is not saved'
        );
        self::assertSame(
            ['action' => 'dead_stock'],
            $memory->fillDefaults('product_data', ['action' => 'dead_stock'], self::ADMIN)
        );
        self::assertSame(
            ['action' => 'low_stock'],
            $memory->fillDefaults('stock_level', ['action' => 'low_stock'], self::ADMIN)
        );
    }

    #[Test]
    public function aSavedValueIsTheOwnersAloneAndOnlyWhileMemoryIsOn(): void
    {
        $memory = (new FakeAdminMemory())->withSaved(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD, 20);

        self::assertNull($memory->recall(self::OTHER_ADMIN, AdminMemory::LOW_STOCK_THRESHOLD));
        $memory->setEnabled(self::ADMIN, false);
        self::assertNull($memory->recall(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD));
        self::assertSame(
            ['action' => 'low_stock'],
            $memory->fillDefaults('product_data', ['action' => 'low_stock'], self::ADMIN)
        );
        $memory->setEnabled(self::ADMIN, true);
        self::assertSame(20, $memory->recall(self::ADMIN, AdminMemory::LOW_STOCK_THRESHOLD), 'Switching off keeps it');
    }

    #[Test]
    public function aWholeNumberInRangeIsStored(): void
    {
        self::assertSame(20, (new FakeAdminMemory())->validate(AdminMemory::LOW_STOCK_THRESHOLD, '20'));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function refused(): iterable
    {
        yield 'unknown key' => ['product_data.low_stock.limit', 20];
        yield 'free text' => [AdminMemory::LOW_STOCK_THRESHOLD, 'twenty'];
        yield 'fraction' => [AdminMemory::LOW_STOCK_THRESHOLD, 2.5];
        yield 'zero' => [AdminMemory::LOW_STOCK_THRESHOLD, 0];
        yield 'too big' => [AdminMemory::LOW_STOCK_THRESHOLD, 1000001];
        yield 'nothing' => [AdminMemory::LOW_STOCK_THRESHOLD, null];
    }

    #[Test]
    #[DataProvider('refused')]
    public function anythingElseIsRefused(string $key, mixed $value): void
    {
        $this->expectException(InvalidPreferenceException::class);

        (new FakeAdminMemory())->validate($key, $value);
    }
}
