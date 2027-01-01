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
use MagoAssistant\Mago\Service\Skills\ResultLimit;

/**
 * Customers who spent less in one period than in an earlier one, over every customer instead of the top
 * spenders of each period: a customer who dropped out of the top 50 is exactly the one to find.
 */
class DecliningCustomersAction implements ActionInterface
{
    private const DEFAULT_LIMIT = 10;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly PeriodParser $periodParser,
        private readonly CustomerOrderTotals $totals
    ) {
    }

    public function getName(): string
    {
        return 'declining_customers';
    }

    public function getDescription(): string
    {
        return 'Customers who spent less in one period than in an earlier period, over all customers, biggest '
            . 'drop first: spent in both periods, orders in both and the change';
    }

    public function getParameterSchema(): array
    {
        return [
            'previous_period' => [
                'type' => 'string',
                'description' => 'The earlier period to compare with: "last_year", "YYYY", "YYYY-MM" or '
                    . '"YYYY-MM-DD:YYYY-MM-DD". Required by declining_customers',
            ],
            'current_period' => [
                'type' => 'string',
                'description' => 'The later period: "this_year", "YYYY", "YYYY-MM" or "YYYY-MM-DD:YYYY-MM-DD". '
                    . 'Compare periods of the same length, or say in the answer that they differ. Required by '
                    . 'declining_customers',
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
            'previous_period' => [PiiClass::PUBLIC],
            'current_period' => [PiiClass::PUBLIC],
            'previous_spent' => [PiiClass::PUBLIC],
            'current_spent' => [PiiClass::PUBLIC],
            'previous_orders' => [PiiClass::PUBLIC],
            'current_orders' => [PiiClass::PUBLIC],
            'change' => [PiiClass::PUBLIC],
            'change_percent' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return CustomerOrderTotals::INSTRUCTIONS;
    }

    public function execute(array $params, int $adminUserId): array
    {
        $previousPeriod = is_string($params['previous_period'] ?? null) ? $params['previous_period'] : '';
        $currentPeriod = is_string($params['current_period'] ?? null) ? $params['current_period'] : '';
        if ($previousPeriod === '' || $currentPeriod === '') {
            return ['error' => 'declining_customers needs previous_period and current_period'];
        }

        [$previousFrom, $previousTo] = $this->periodParser->parse($previousPeriod);
        [$currentFrom, $currentTo] = $this->periodParser->parse($currentPeriod);
        if ($previousTo >= $currentFrom) {
            return ['error' => 'previous_period must end before current_period starts'];
        }

        $connection = $this->resourceConnection->getConnection();
        $inPrevious = $connection->quoteInto('o.created_at BETWEEN ?', $previousFrom)
            . $connection->quoteInto(' AND ?', $previousTo);
        $inCurrent = $connection->quoteInto('o.created_at BETWEEN ?', $currentFrom)
            . $connection->quoteInto(' AND ?', $currentTo);

        // Only customers who bought in the earlier period can have spent less; the later period may be empty.
        $declining = $this->totals->orders()
            ->columns($this->totals->customerColumns() + [
                'previous_spent' => new Expression("SUM(CASE WHEN $inPrevious THEN o.grand_total ELSE 0 END)"),
                'current_spent' => new Expression("SUM(CASE WHEN $inCurrent THEN o.grand_total ELSE 0 END)"),
                'previous_orders' => new Expression("SUM($inPrevious)"),
                'current_orders' => new Expression("SUM($inCurrent)"),
            ])
            ->where("($inPrevious) OR ($inCurrent)")
            ->group('o.customer_id');
        $declining->having('previous_spent > current_spent');

        $rows = $connection->fetchAll(
            (clone $declining)
                ->order([new Expression('previous_spent - current_spent DESC'), 'o.customer_id ASC'])
                ->limit(ResultLimit::fromParams($params, self::DEFAULT_LIMIT))
        );

        return [
            'previous_period' => $previousPeriod,
            'current_period' => $currentPeriod,
            'customers' => array_map(fn (array $row): array => $this->row($row), $rows),
            'total_count' => (int)$connection->fetchOne(
                $connection->select()->from(['declining' => $declining], ['COUNT(*)'])
            ),
            'note' => CustomerOrderTotals::NOTE,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function row(array $row): array
    {
        $previous = $this->totals->money($row['previous_spent']);
        $current = $this->totals->money($row['current_spent']);

        return $this->totals->customer($row) + [
            'previous_spent' => $previous,
            'current_spent' => $current,
            'previous_orders' => (int)$row['previous_orders'],
            'current_orders' => (int)$row['current_orders'],
            'change' => round($current - $previous, 2),
            'change_percent' => round(($current - $previous) / $previous * 100, 1),
        ];
    }
}
