<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Store\CurrencyRates;

use Magento\Directory\Model\ResourceModel\Currency as CurrencyResource;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MagoAssistant\Mago\Service\Skills\Store\CurrencyRates\CompareWithEcbAction;
use MagoAssistant\Mago\Service\Skills\Store\CurrencyRates\EcbRates;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CompareWithEcbActionTest extends TestCase
{
    private const ECB = ['date' => '2026-12-24', 'rates' => ['EUR' => 1.0, 'USD' => 1.08, 'GBP' => 0.84]];

    #[Test]
    public function itFlagsADeviatingRateAndOneTheEcbDoesNotPublishBeforeTheOnesThatMatch(): void
    {
        $result = $this->action(
            [['EUR', ['EUR', 'USD', 'GBP', 'CHF']], ['EUR', ['EUR', 'USD']]],
            ['EUR' => ['USD' => 1.0850, 'GBP' => 0.80]]
        )->execute([], 1);

        self::assertSame('2026-12-24', $result['ecb_date']);
        self::assertSame(2, $result['flagged_count']);
        self::assertFalse($result['scheduled_import']);
        $byCurrency = array_column($result['rates'], null, 'currency');
        self::assertSame(['ok', 0.46], [$byCurrency['USD']['status'], $byCurrency['USD']['difference_percent']]);
        self::assertSame(['deviates', -4.76], [$byCurrency['GBP']['status'], $byCurrency['GBP']['difference_percent']]);
        self::assertSame('not_published_by_ecb', $byCurrency['CHF']['status']);
        self::assertSame('ok', end($result['rates'])['status'], 'Flagged rates come first');
        self::assertCount(3, $result['rates'], 'A currency two store views show is compared once');
    }

    #[Test]
    public function aBaseCurrencyOtherThanTheEuroIsComparedWithTheEcbCrossRate(): void
    {
        $result = $this->action([['USD', ['USD', 'EUR']]], ['USD' => ['EUR' => 0.80]])->execute([], 1);

        self::assertSame(0.925926, $result['rates'][0]['ecb_rate']);
        self::assertSame('deviates', $result['rates'][0]['status']);
    }

    #[Test]
    public function aRateTheStoreLacksIsReportedAsMissing(): void
    {
        $result = $this->action([['EUR', ['EUR', 'USD']]], ['EUR' => []])
            ->execute(['threshold_percent' => 5], 1);

        self::assertSame('missing_in_store', $result['rates'][0]['status']);
        self::assertSame(5.0, $result['threshold_percent']);
    }

    #[Test]
    public function aDisabledStoreViewIsLeftOut(): void
    {
        $result = $this->action([['EUR', ['EUR']], ['EUR', ['EUR', 'USD'], false]], [])->execute([], 1);

        self::assertArrayHasKey('message', $result);
    }

    #[Test]
    public function aStoreWithOnlyItsBaseCurrencyHasNoRatesToCompare(): void
    {
        $result = $this->action([['EUR', ['EUR']]], [])->execute([], 1);

        self::assertSame(['message'], array_keys($result));
    }

    #[Test]
    public function anUnreachableEcbIsAnErrorTheAdminCanActOn(): void
    {
        $ecb = $this->createMock(EcbRates::class);
        $ecb->method('latest')->willReturn(null);
        $action = new CompareWithEcbAction(
            $ecb,
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(CurrencyResource::class),
            $this->createMock(ScopeConfigInterface::class)
        );

        self::assertStringContainsString('could not be fetched', $action->execute([], 1)['error']);
    }

    /**
     * @param list<array{0: string, 1: list<string>, 2?: bool}> $stores Base currency, displayed currencies and
     *     whether the store view is active
     * @param array<string, array<string, float>> $storeRates
     */
    private function action(array $stores, array $storeRates): CompareWithEcbAction
    {
        $ecb = $this->createMock(EcbRates::class);
        $ecb->method('latest')->willReturn(self::ECB);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn(array_map(function (array $store): Store {
            $mock = $this->createMock(Store::class);
            $mock->method('getBaseCurrencyCode')->willReturn($store[0]);
            $mock->method('getAvailableCurrencyCodes')->willReturn($store[1]);
            $mock->method('isActive')->willReturn($store[2] ?? true);

            return $mock;
        }, $stores));
        $currencyResource = $this->createMock(CurrencyResource::class);
        $currencyResource->method('getCurrencyRates')->willReturnCallback(
            static fn (string $base): array => $storeRates[$base] ?? []
        );

        return new CompareWithEcbAction(
            $ecb,
            $storeManager,
            $currencyResource,
            $this->createMock(ScopeConfigInterface::class)
        );
    }
}
