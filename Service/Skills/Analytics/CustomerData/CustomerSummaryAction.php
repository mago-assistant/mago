<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\CustomerData;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Skills\PeriodParser;

/**
 * One customer's order totals per period, so "revenue of this customer this year" or "their average order
 * value per year" is one query instead of paging through their orders.
 */
class CustomerSummaryAction implements ActionInterface
{
    private const MAX_PERIODS = 24;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly PeriodParser $periodParser,
        private readonly CustomerOrderTotals $totals
    ) {
    }

    public function getName(): string
    {
        return 'customer_summary';
    }

    public function getDescription(): string
    {
        return 'One customer\'s order count, total spent, average order value and first and last order, per '
            . 'period. Use it for a customer\'s revenue or average order value instead of listing their orders';
    }

    public function getParameterSchema(): array
    {
        return [
            'customer' => [
                'type' => 'string',
                'description' => 'The customer: their customer id token as it came back, the number when the '
                    . 'administrator typed one, or their email address. Never a name: look a named customer up '
                    . 'with lookup_customer first. Required by customer_summary',
            ],
            'periods' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'One or more periods, each "this_year", "last_year", "all", "YYYY" for a year, '
                    . '"YYYY-MM" for a month or "YYYY-MM-DD:YYYY-MM-DD"; per year is ["2024", "2025", "2026"]. '
                    . 'At most ' . self::MAX_PERIODS . '. Defaults to ["all"]',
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
            'period' => [PiiClass::PUBLIC],
            'order_count' => [PiiClass::PUBLIC],
            'total_spent' => [PiiClass::PUBLIC],
            'average_order_value' => [PiiClass::PUBLIC],
            'first_order' => [PiiClass::PUBLIC],
            'last_order' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return CustomerOrderTotals::INSTRUCTIONS;
    }

    public function execute(array $params, int $adminUserId): array
    {
        $customerId = $this->totals->customerId(
            is_scalar($params['customer'] ?? null) ? (string)$params['customer'] : ''
        );
        if ($customerId === null) {
            return ['error' => 'customer_summary needs the customer id token or the email address of a registered '
                . 'customer. Look the customer up with lookup_customer first.'];
        }

        $periods = array_values(array_filter(
            is_array($params['periods'] ?? null) ? $params['periods'] : ['all'],
            'is_string'
        )) ?: ['all'];
        if (count($periods) > self::MAX_PERIODS) {
            return ['error' => 'customer_summary takes at most ' . self::MAX_PERIODS . ' periods'];
        }

        return [
            'customer_id' => $customerId,
            'periods' => array_map(fn (string $period): array => $this->summary($customerId, $period), $periods),
            'note' => CustomerOrderTotals::NOTE,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(int $customerId, string $period): array
    {
        [$from, $to] = $this->periodParser->parse($period);
        $row = $this->resourceConnection->getConnection()->fetchRow(
            $this->totals->orders()
                ->columns([
                    'order_count' => new Expression('COUNT(*)'),
                    'total_spent' => new Expression('SUM(o.grand_total)'),
                    'first_order' => new Expression('MIN(o.created_at)'),
                    'last_order' => new Expression('MAX(o.created_at)'),
                ])
                ->where('o.customer_id = ?', $customerId)
                ->where('o.created_at >= ?', $from)
                ->where('o.created_at <= ?', $to)
        ) ?: [];

        $orderCount = (int)($row['order_count'] ?? 0);
        $totalSpent = $this->totals->money($row['total_spent'] ?? 0);

        return [
            'period' => $period,
            'order_count' => $orderCount,
            'total_spent' => $totalSpent,
            'average_order_value' => $orderCount === 0 ? 0.0 : $this->totals->money($totalSpent / $orderCount),
            'first_order' => $this->totals->date($row['first_order'] ?? null),
            'last_order' => $this->totals->date($row['last_order'] ?? null),
        ];
    }
}
