<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\SalesData;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\PeriodParser;
use MagoAssistant\Mago\Service\Skills\ResultLimit;
use MagoAssistant\Mago\Service\Time\StoreTime;

/**
 * The products one customer bought, added up over their orders, so "which towels does this customer
 * always order?" takes one query instead of reading their orders one by one.
 */
class CustomerProductsAction implements ActionInterface
{
    private const DEFAULT_PERIOD = 'all';
    private const DEFAULT_LIMIT = 20;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly PeriodParser $periodParser,
        private readonly StoreTime $storeTime
    ) {
    }

    public function getName(): string
    {
        return 'customer_products';
    }

    public function getDescription(): string
    {
        return 'The products one customer bought over a period, most ordered first: total quantity, number '
            . 'of orders and when they last ordered it';
    }

    public function getParameterSchema(): array
    {
        return [
            'customer' => [
                'type' => 'string',
                'description' => 'The customer: their customer id token as it came back (from lookup_customer or '
                    . 'an order), the number when the administrator typed one, or their email address. Never a name: '
                    . 'look a named customer up with customer_data lookup_customer first. Required by '
                    . 'customer_products',
            ],
            'product' => [
                'type' => 'string',
                'description' => 'Only products whose name or SKU contains this, such as "towel"',
            ],
            'period' => [
                'type' => 'string',
                'description' => 'Time period (default: "all"): "30days", "this_year", "all", "YYYY-MM" for a '
                    . 'month, or "YYYY-MM-DD:YYYY-MM-DD" for a custom range',
            ],
            'limit' => [
                'type' => 'integer',
                'description' => 'Number of products (default: ' . self::DEFAULT_LIMIT . ', max: '
                    . ResultLimit::MAX . ')',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return 'Magento_Sales::sales';
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * The result holds products only: nothing about the customer it was asked for.
     */
    public function getFieldClassification(): array
    {
        return [
            'period' => [PiiClass::PUBLIC],
            'sku' => [PiiClass::PUBLIC],
            'name' => [PiiClass::PUBLIC],
            'qty_ordered' => [PiiClass::PUBLIC],
            'order_count' => [PiiClass::PUBLIC],
            'last_ordered' => [PiiClass::PUBLIC],
            'products_not_shown' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'customer_products takes no name: when the administrator names a customer, look them up with '
            . 'customer_data lookup_customer first and pass the customer id token it returns. Pass an email '
            . 'address straight away.';
    }

    public function execute(array $params, int $adminUserId): array
    {
        $customer = trim(is_scalar($params['customer'] ?? null) ? (string)$params['customer'] : '');
        if (!str_contains($customer, '@') && !ctype_digit($customer)) {
            return ['error' => 'customer_products needs the customer id token or their email address. '
                . 'Look the customer up with customer_data lookup_customer first.'];
        }

        $period = (string)($params['period'] ?? self::DEFAULT_PERIOD);
        $product = trim(is_scalar($params['product'] ?? null) ? (string)$params['product'] : '');
        $connection = $this->resourceConnection->getConnection();
        $products = $this->select($customer, $period, $product);

        $rows = $connection->fetchAll(
            (clone $products)
                ->order(['qty_ordered DESC', 'oi.sku ASC'])
                ->limit(ResultLimit::fromParams($params, self::DEFAULT_LIMIT))
        );
        $total = count($rows) === 0
            ? 0
            : (int)$connection->fetchOne($connection->select()->from(['products' => $products], ['COUNT(*)']));

        return ['period' => $period, 'products' => array_map($this->row(...), $rows)]
            + ($total > count($rows) ? ['products_not_shown' => $total - count($rows)] : []);
    }

    /**
     * One row per SKU. Child items of a configurable or bundle are left out: their parent line holds the
     * quantity. Canceled and closed orders do not count as bought.
     */
    private function select(string $customer, string $period, string $product): Select
    {
        [$from, $to] = $this->periodParser->parse($period);
        $select = $this->resourceConnection->getConnection()->select()
            ->from(['oi' => $this->resourceConnection->getTableName('sales_order_item')], [
                'sku' => 'oi.sku',
                'name' => new Expression('MAX(oi.name)'),
                'qty_ordered' => new Expression('SUM(oi.qty_ordered)'),
                'order_count' => new Expression('COUNT(DISTINCT oi.order_id)'),
                'last_ordered' => new Expression('MAX(o.created_at)'),
            ])
            ->join(['o' => $this->resourceConnection->getTableName('sales_order')], 'o.entity_id = oi.order_id', [])
            ->where(str_contains($customer, '@') ? 'o.customer_email = ?' : 'o.customer_id = ?', $customer)
            ->where('o.created_at >= ?', $from)
            ->where('o.created_at <= ?', $to)
            ->where('o.state NOT IN (?)', ['canceled', 'closed'])
            ->where('oi.parent_item_id IS NULL')
            ->group('oi.sku');

        if ($product !== '') {
            $select->where('oi.sku LIKE ? OR oi.name LIKE ?', '%' . $product . '%');
        }

        return $select;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string|int|float>
     */
    private function row(array $row): array
    {
        return [
            'sku' => (string)$row['sku'],
            'name' => (string)$row['name'],
            'qty_ordered' => (float)$row['qty_ordered'],
            'order_count' => (int)$row['order_count'],
            'last_ordered' => $this->storeTime->toLocal((string)$row['last_ordered']),
        ];
    }
}
