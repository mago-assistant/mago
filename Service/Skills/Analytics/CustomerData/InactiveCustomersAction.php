<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\CustomerData;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\ResultLimit;
use MagoAssistant\Mago\Service\Time\StoreTime;

/**
 * Customers who ordered regularly and then stopped: "which customers are we about to lose?"
 */
class InactiveCustomersAction implements ActionInterface
{
    private const DEFAULT_INACTIVE_DAYS = 180;
    private const DEFAULT_MIN_ORDERS = 2;
    private const DEFAULT_LIMIT = 10;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly StoreTime $storeTime,
        private readonly CustomerOrderTotals $totals
    ) {
    }

    public function getName(): string
    {
        return 'inactive_customers';
    }

    public function getDescription(): string
    {
        return 'Customers whose last order is before a date while they ordered at least a number of times before '
            . 'it, biggest spenders first: customers who stopped ordering';
    }

    public function getParameterSchema(): array
    {
        return [
            'inactive_since' => [
                'type' => 'string',
                'description' => 'No order since this date (YYYY-MM-DD) or this many days ago (e.g. "90"). Defaults '
                    . 'to ' . self::DEFAULT_INACTIVE_DAYS . ' days',
            ],
            'min_orders' => [
                'type' => 'integer',
                'description' => 'Orders the customer placed before that, at least (default: '
                    . self::DEFAULT_MIN_ORDERS . ')',
            ],
            'min_spent' => [
                'type' => 'number',
                'description' => 'Total the customer spent before that, at least (default: no minimum)',
            ],
            'limit' => [
                'type' => 'integer',
                'description' => 'Number of results (default: 10, max: ' . ResultLimit::MAX . ')',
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

    public function getFieldClassification(): array
    {
        return CustomerOrderTotals::CUSTOMER_FIELDS + [
            'inactive_since' => [PiiClass::PUBLIC],
            'last_order' => [PiiClass::PUBLIC],
            'order_count' => [PiiClass::PUBLIC],
            'total_spent' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return CustomerOrderTotals::INSTRUCTIONS;
    }

    public function execute(array $params, int $adminUserId): array
    {
        $since = $this->since(is_scalar($params['inactive_since'] ?? null) ? (string)$params['inactive_since'] : '');
        if ($since === null) {
            return ['error' => 'inactive_since must be a date (YYYY-MM-DD) or a number of days'];
        }

        $customers = $this->select(
            $this->storeTime->toUtc($since . ' 00:00:00'),
            max(1, (int)($params['min_orders'] ?? self::DEFAULT_MIN_ORDERS)),
            (float)($params['min_spent'] ?? 0)
        );
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            (clone $customers)
                ->order(['total_spent DESC', 'o.customer_id ASC'])
                ->limit(ResultLimit::fromParams($params, self::DEFAULT_LIMIT))
        );

        return [
            'inactive_since' => $since,
            'customers' => array_map(fn (array $row): array => $this->totals->customer($row) + [
                'last_order' => $this->totals->date($row['last_order']),
                'order_count' => (int)$row['order_count'],
                'total_spent' => $this->totals->money($row['total_spent']),
            ], $rows),
            'total_count' => (int)$connection->fetchOne(
                $connection->select()->from(['customers' => $customers], ['COUNT(*)'])
            ),
            'note' => CustomerOrderTotals::NOTE,
        ];
    }

    /**
     * Every order of a customer counts towards "before": a customer with an order after the date is not inactive.
     */
    private function select(string $sinceUtc, int $minOrders, float $minSpent): Select
    {
        $select = $this->totals->orders()
            ->columns($this->totals->customerColumns() + [
                'last_order' => new Expression('MAX(o.created_at)'),
                'order_count' => new Expression('COUNT(*)'),
                'total_spent' => new Expression('SUM(o.grand_total)'),
            ])
            ->group('o.customer_id');
        $select->having('MAX(o.created_at) < ?', $sinceUtc);
        $select->having('COUNT(*) >= ?', $minOrders);

        if ($minSpent > 0) {
            $select->having('SUM(o.grand_total) >= ?', $minSpent);
        }

        return $select;
    }

    /**
     * The local date the inactivity starts, from a date or a number of days ago
     */
    private function since(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            $value = (string)self::DEFAULT_INACTIVE_DAYS;
        }

        if (ctype_digit($value)) {
            return $this->storeTime->now()->modify('-' . (int)$value . ' days')->format('Y-m-d');
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }
}
