<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Skills\Analytics\CustomerData;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\CustomerSummaryAction;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\DecliningCustomersAction;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\InactiveCustomersAction;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The per-customer totals add up every order in SQL. The orders sit in 2001 and 2002, so the store's own orders
 * never fall into the periods asked about.
 */
final class CustomerAggregatesTest extends TestCase
{
    private const ADMIN_USER_ID = 1;

    private ResourceConnection $resourceConnection;

    protected function setUp(): void
    {
        $this->resourceConnection = MagentoObjectManager::get()->get(ResourceConnection::class);
        $this->connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection()->rollBack();
    }

    #[Test]
    public function aSummaryAddsUpAllOrdersOfOneCustomerPerPeriod(): void
    {
        $customer = $this->customer('summary');
        foreach (range(1, 60) as $day) {
            $this->order($customer, '2001-03-01 12:00:00', 10.00);
        }
        $this->order($customer, '2002-05-10 12:00:00', 100.00);
        $this->order($customer, '2002-05-11 12:00:00', 50.00, 'canceled');
        $this->order(null, '2002-05-12 12:00:00', 75.00);

        $result = $this->summary([
            'customer' => (string)$customer,
            'periods' => ['2001', '2002', '2001-01-01:2002-12-31'],
        ]);

        [$first, $second, $both] = $result['periods'];
        self::assertSame(60, $first['order_count'], 'More orders than one list shows');
        self::assertSame(600.0, $first['total_spent']);
        self::assertSame(10.0, $first['average_order_value']);
        self::assertSame(1, $second['order_count'], 'A canceled order and a guest order do not count');
        self::assertSame(100.0, $second['total_spent']);
        self::assertSame(61, $both['order_count']);
        self::assertStringStartsWith('2001-03-01', (string)$both['first_order']);
        self::assertStringStartsWith('2002-05-10', (string)$both['last_order']);
        self::assertStringContainsString('guest orders are not counted', $result['note']);
    }

    #[Test]
    public function aSummaryFindsTheCustomerByEmail(): void
    {
        $customer = $this->customer('byemail');
        $this->order($customer, '2001-03-01 12:00:00', 25.00);

        $result = $this->summary(['customer' => 'mago-458-byemail@example.com', 'periods' => ['2001']]);

        self::assertSame($customer, $result['customer_id']);
        self::assertSame(25.0, $result['periods'][0]['total_spent']);
    }

    #[Test]
    public function inactiveCustomersOrderedBeforeTheDateAndNotSince(): void
    {
        $regular = $this->customer('regular');
        $this->order($regular, '2001-01-10 12:00:00', 300.00);
        $this->order($regular, '2001-02-10 12:00:00', 300.00);
        $small = $this->customer('small');
        $this->order($small, '2001-01-10 12:00:00', 20.00);
        $this->order($small, '2001-02-10 12:00:00', 20.00);
        $once = $this->customer('once');
        $this->order($once, '2001-01-10 12:00:00', 900.00);
        $stillActive = $this->customer('active');
        $this->order($stillActive, '2001-01-10 12:00:00', 500.00);
        $this->order($stillActive, '2001-08-10 12:00:00', 500.00);

        $result = $this->action(InactiveCustomersAction::class)
            ->execute(['inactive_since' => '2001-06-01', 'min_orders' => 2], self::ADMIN_USER_ID);

        self::assertSame([$regular, $small], array_column($result['customers'], 'customer_id'));
        self::assertSame(2, $result['total_count']);
        self::assertSame(600.0, $result['customers'][0]['total_spent']);
        self::assertSame(2, $result['customers'][0]['order_count']);
        self::assertStringStartsWith('2001-02-10', (string)$result['customers'][0]['last_order']);

        $big = $this->action(InactiveCustomersAction::class)
            ->execute(['inactive_since' => '2001-06-01', 'min_orders' => 1, 'min_spent' => 500], self::ADMIN_USER_ID);
        self::assertSame([$once, $regular], array_column($big['customers'], 'customer_id'));
    }

    #[Test]
    public function decliningCustomersCompareTwoPeriodsOverEveryCustomer(): void
    {
        $dropped = $this->customer('dropped');
        $this->order($dropped, '2001-04-10 12:00:00', 1000.00);
        $halved = $this->customer('halved');
        $this->order($halved, '2001-04-10 12:00:00', 400.00);
        $this->order($halved, '2001-05-10 12:00:00', 400.00);
        $this->order($halved, '2002-04-10 12:00:00', 400.00);
        $grew = $this->customer('grew');
        $this->order($grew, '2001-04-10 12:00:00', 100.00);
        $this->order($grew, '2002-04-10 12:00:00', 200.00);
        $new = $this->customer('new');
        $this->order($new, '2002-04-10 12:00:00', 200.00);

        $result = $this->action(DecliningCustomersAction::class)
            ->execute(['previous_period' => '2001', 'current_period' => '2002', 'limit' => 1], self::ADMIN_USER_ID);

        self::assertSame(2, $result['total_count'], 'Only the customers who spent less');
        self::assertCount(1, $result['customers'], 'The limit cuts the list, not the count');
        self::assertSame($dropped, $result['customers'][0]['customer_id'], 'Biggest drop first');
        self::assertSame(0.0, $result['customers'][0]['current_spent']);
        self::assertSame(-100.0, $result['customers'][0]['change_percent']);

        $all = $this->action(DecliningCustomersAction::class)
            ->execute(['previous_period' => '2001', 'current_period' => '2002'], self::ADMIN_USER_ID);
        $second = $all['customers'][1];
        self::assertSame($halved, $second['customer_id']);
        self::assertSame(
            [800.0, 400.0, 2, 1, -400.0, -50.0],
            [
                $second['previous_spent'],
                $second['current_spent'],
                $second['previous_orders'],
                $second['current_orders'],
                $second['change'],
                $second['change_percent'],
            ]
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function summary(array $params): array
    {
        return $this->action(CustomerSummaryAction::class)->execute($params, self::ADMIN_USER_ID);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function action(string $class): object
    {
        return MagentoObjectManager::get()->get($class);
    }

    private function customer(string $name): int
    {
        $table = $this->resourceConnection->getTableName('customer_entity');
        $this->connection()->insert($table, [
            'website_id' => 1,
            'store_id' => 1,
            'group_id' => 1,
            'email' => 'mago-458-' . $name . '@example.com',
            'firstname' => 'Test',
            'lastname' => ucfirst($name),
        ]);

        return (int)$this->connection()->lastInsertId($table);
    }

    private function order(?int $customerId, string $createdAt, float $grandTotal, string $state = 'processing'): void
    {
        $this->connection()->insert($this->resourceConnection->getTableName('sales_order'), [
            'state' => $state,
            'status' => $state,
            'store_id' => 1,
            'created_at' => $createdAt,
            'customer_id' => $customerId,
            'customer_is_guest' => $customerId === null ? 1 : 0,
            'customer_firstname' => 'Test',
            'customer_lastname' => 'Customer',
            'customer_email' => 'mago-458@example.com',
            'grand_total' => $grandTotal,
            'base_grand_total' => $grandTotal,
        ]);
    }

    private function connection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }
}
