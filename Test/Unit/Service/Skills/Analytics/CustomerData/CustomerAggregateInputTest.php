<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Analytics\CustomerData;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\CustomerOrderTotals;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\CustomerSummaryAction;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\DecliningCustomersAction;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\InactiveCustomersAction;
use MagoAssistant\Mago\Service\Skills\PeriodParser;
use MagoAssistant\Mago\Service\Time\StoreTime;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the per-customer reports refuse before they query anything. The sums themselves are covered by the
 * integration test against MySQL.
 */
final class CustomerAggregateInputTest extends TestCase
{
    private ResourceConnection $resourceConnection;
    private StoreTime $storeTime;

    protected function setUp(): void
    {
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->resourceConnection->expects(self::never())->method('getConnection');
        $this->storeTime = new StoreTime($this->createStub(TimezoneInterface::class));
    }

    #[Test]
    public function aSummaryNeverTakesAName(): void
    {
        $result = $this->summary()->execute(['customer' => 'Petra Proef'], 1);

        self::assertStringContainsString('lookup_customer', $result['error']);
    }

    #[Test]
    public function aSummaryCapsTheNumberOfPeriods(): void
    {
        $result = $this->summary()->execute(['customer' => '7', 'periods' => array_fill(0, 25, '2001')], 1);

        self::assertStringContainsString('at most 24 periods', $result['error']);
    }

    #[Test]
    public function inactiveCustomersRefuseADateThatIsNoDate(): void
    {
        $action = new InactiveCustomersAction($this->resourceConnection, $this->storeTime, $this->totals());

        $result = $action->execute(['inactive_since' => '2001-02-30'], 1);

        self::assertArrayHasKey('error', $result);
    }

    #[Test]
    public function decliningCustomersNeedTwoPeriodsInOrder(): void
    {
        $action = new DecliningCustomersAction(
            $this->resourceConnection,
            new PeriodParser($this->storeTime),
            $this->totals()
        );

        self::assertArrayHasKey('error', $action->execute(['previous_period' => '2001'], 1));
        self::assertSame(
            ['error' => 'previous_period must end before current_period starts'],
            $action->execute(['previous_period' => '2002', 'current_period' => '2001'], 1)
        );
    }

    #[Test]
    public function everyReportTellsTheModelToSayGuestOrdersAreLeftOut(): void
    {
        $periodParser = new PeriodParser($this->storeTime);
        $actions = [
            $this->summary(),
            new InactiveCustomersAction($this->resourceConnection, $this->storeTime, $this->totals()),
            new DecliningCustomersAction($this->resourceConnection, $periodParser, $this->totals()),
        ];

        foreach ($actions as $action) {
            self::assertStringContainsString('guest orders are not included', $action->getInstructions());
        }
    }

    #[Test]
    public function listDocumentsPointsPerCustomerTotalsToTheseReports(): void
    {
        $description = (new \ReflectionClass(
            \MagoAssistant\Mago\Service\Skills\Sales\OrderManager\ListDocumentsAction::class
        ))->newInstanceWithoutConstructor()->getDescription();

        self::assertStringContainsString('customer_summary, inactive_customers or declining_customers', $description);
    }

    private function summary(): CustomerSummaryAction
    {
        return new CustomerSummaryAction(
            $this->resourceConnection,
            new PeriodParser($this->storeTime),
            $this->totals()
        );
    }

    private function totals(): CustomerOrderTotals
    {
        return new CustomerOrderTotals(
            $this->resourceConnection,
            $this->createStub(SecureAdminUrl::class),
            $this->storeTime
        );
    }
}
