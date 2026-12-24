<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Skills\Analytics\SalesData;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Skills\Analytics\SalesData\CustomerProductsAction;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use MagoAssistant\Mago\Test\Integration\Service\Skills\Sales\OrderManager\SalesDocumentFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CustomerProductsActionTest extends TestCase
{
    private const CREATED_AT = '2001-02-10 12:00:00';
    private const PERIOD = '2001-02-10:2001-02-10';
    private const ADMIN_USER_ID = 1;

    private SalesDocumentFixture $fixture;
    private CustomerProductsAction $action;
    private int $customerId;
    private int $otherCustomerId;

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->fixture = new SalesDocumentFixture($objectManager->get(ResourceConnection::class), self::CREATED_AT);
        $this->action = $objectManager->get(CustomerProductsAction::class);
        $this->fixture->begin();
        $this->customerId = $this->customer($objectManager->get(ResourceConnection::class), 'one');
        $this->otherCustomerId = $this->customer($objectManager->get(ResourceConnection::class), 'two');
    }

    protected function tearDown(): void
    {
        $this->fixture->rollBack();
    }

    #[Test]
    public function itAddsUpWhatOneCustomerBoughtOverTheirOrders(): void
    {
        $first = $this->customerOrder('IT-1001');
        $this->fixture->item($first, 'TOWEL-L', 'Hand towel', 10, 4.50);
        $second = $this->customerOrder('IT-1002');
        $this->fixture->item($second, 'TOWEL-L', 'Hand towel', 5, 4.50);
        $this->fixture->order('IT-1003', ['customer_id' => $this->otherCustomerId, 'sku' => 'OTHER']);
        $this->fixture->order('IT-1004', ['customer_id' => $this->customerId, 'status' => 'canceled', 'sku' => 'GONE']);

        $result = $this->products(['customer' => (string)$this->customerId]);

        self::assertSame(['TOWEL-L', 'FJORD-300'], array_column($result['products'], 'sku'));
        self::assertSame(15.0, $result['products'][0]['qty_ordered']);
        self::assertSame(2, $result['products'][0]['order_count']);
        self::assertSame(2, $result['products'][1]['order_count']);
    }

    #[Test]
    public function itFiltersOnPartOfTheNameOrSku(): void
    {
        $orderId = $this->customerOrder('IT-1001');
        $this->fixture->item($orderId, 'BAG-60L', 'Waste bag 60 litre');
        $this->fixture->item($orderId, 'TOWEL-L', 'Hand towel');

        $byName = $this->products(['customer' => (string)$this->customerId, 'product' => 'waste']);
        $bySku = $this->products(['customer' => (string)$this->customerId, 'product' => 'BAG-']);

        self::assertSame(['BAG-60L'], array_column($byName['products'], 'sku'));
        self::assertSame(['BAG-60L'], array_column($bySku['products'], 'sku'));
    }

    #[Test]
    public function aGuestIsFoundByEmail(): void
    {
        $this->fixture->order('IT-1001', ['email' => 'guest.buyer@example.com', 'sku' => 'GUEST-1']);

        $result = $this->products(['customer' => 'guest.buyer@example.com']);

        self::assertSame(['GUEST-1'], array_column($result['products'], 'sku'));
    }

    #[Test]
    public function itSaysHowManyProductsAreLeftOut(): void
    {
        $orderId = $this->customerOrder('IT-1001');
        $this->fixture->item($orderId, 'BAG-1', 'Waste bag 1');
        $this->fixture->item($orderId, 'BAG-2', 'Waste bag 2');

        $result = $this->products(['customer' => (string)$this->customerId, 'limit' => 1]);

        self::assertCount(1, $result['products']);
        self::assertSame(2, $result['products_not_shown']);
    }

    private function customer(ResourceConnection $resourceConnection, string $name): int
    {
        $connection = $resourceConnection->getConnection();
        $connection->insert($resourceConnection->getTableName('customer_entity'), [
            'email' => 'it-customer-products-' . $name . '@example.com',
            'firstname' => 'Test',
            'lastname' => $name,
        ]);

        return (int)$connection->lastInsertId();
    }

    private function customerOrder(string $number): int
    {
        return $this->fixture->order($number, ['customer_id' => $this->customerId]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function products(array $params): array
    {
        return $this->action->execute($params + ['period' => self::PERIOD], self::ADMIN_USER_ID);
    }
}
