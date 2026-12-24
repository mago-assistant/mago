<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Analytics\SalesData;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Skills\Analytics\SalesData\CustomerProductsAction;
use MagoAssistant\Mago\Service\Skills\PeriodParser;
use MagoAssistant\Mago\Service\Time\StoreTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CustomerProductsActionTest extends TestCase
{
    /**
     * A name matches several customers, or a guest by part of their name: the model has to look the customer
     * up first, so the products always belong to the one customer the admin meant.
     *
     * @param array<string, mixed> $params
     */
    #[Test]
    #[DataProvider('noCustomer')]
    public function itNeedsTheCustomerIdOrEmailAndQueriesNothingWithout(array $params): void
    {
        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');
        $action = new CustomerProductsAction(
            $resourceConnection,
            $this->createStub(PeriodParser::class),
            $this->createStub(StoreTime::class)
        );

        $result = $action->execute($params, 1);

        self::assertStringContainsString('lookup_customer', $result['error']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function noCustomer(): array
    {
        return [
            'nothing' => [[]],
            'a name' => [['customer' => 'Jan de Vries']],
            'an empty string' => [['customer' => '  ']],
            'not a string' => [['customer' => ['1']]],
        ];
    }

    #[Test]
    public function itNeedsTheSalesPermissionAndChangesNothing(): void
    {
        $action = new CustomerProductsAction(
            $this->createStub(ResourceConnection::class),
            $this->createStub(PeriodParser::class),
            $this->createStub(StoreTime::class)
        );

        self::assertSame('Magento_Sales::sales', $action->getAclResource());
        self::assertTrue($action->isReadOnly());
    }
}
