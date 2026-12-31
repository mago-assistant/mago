<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * What was ordered: one line per product as the customer chose it. The child items of a configurable or
 * bundle product are left out, as their parent line already holds the quantity and price.
 */
class OrderLines
{
    public const FIELD_CLASSIFICATION = [
        'sku' => [PiiClass::PUBLIC],
        'name' => [PiiClass::PUBLIC],
        'qty_ordered' => [PiiClass::PUBLIC],
        'price' => [PiiClass::PUBLIC],
        'row_total' => [PiiClass::PUBLIC],
        'lines_not_shown' => [PiiClass::PUBLIC],
    ];

    public const LIMIT = 50;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array{lines: list<array<string, string|float>>, lines_not_shown?: int}
     */
    public function ofOrder(int $orderId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $this->select($orderId)
                ->columns(['sku', 'name', 'qty_ordered', 'price', 'row_total'])
                ->order('item_id ASC')
                ->limit(self::LIMIT)
        );

        $lines = array_values(array_map(static fn (array $row): array => [
            'sku' => (string)$row['sku'],
            'name' => (string)$row['name'],
            'qty_ordered' => (float)$row['qty_ordered'],
            'price' => round((float)$row['price'], 2),
            'row_total' => round((float)$row['row_total'], 2),
        ], $rows));

        $notShown = count($lines) < self::LIMIT
            ? 0
            : (int)$connection->fetchOne($this->select($orderId)->columns(['COUNT(*)'])) - count($lines);

        return ['lines' => $lines] + ($notShown > 0 ? ['lines_not_shown' => $notShown] : []);
    }

    private function select(int $orderId): Select
    {
        return $this->resourceConnection->getConnection()->select()
            ->from($this->resourceConnection->getTableName('sales_order_item'), [])
            ->where('order_id = ?', $orderId)
            ->where('parent_item_id IS NULL');
    }
}
