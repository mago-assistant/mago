<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document;

use Magento\Framework\App\ResourceConnection;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepositoryInterface;

/**
 * The channels orders come in through, such as an OCI punch-out, as the merchant described them in the
 * configuration: a name and what the orders of that channel have in common.
 */
class OrderChannels
{
    public const BY_CUSTOMER_GROUP = 'customer_group';
    public const BY_STORE_VIEW = 'store_view';
    public const BY_PAYMENT_METHOD = 'payment_method';
    public const BY_ORDER_FIELD = 'order_field';

    public function __construct(
        private readonly ConfigRepositoryInterface $configRepository,
        private readonly ResourceConnection $resourceConnection,
        private readonly PaymentHelper $paymentHelper
    ) {
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_column($this->configRepository->getOrderChannels(), 'name');
    }

    /**
     * @throws \InvalidArgumentException When the channel does not exist or no longer matches the store
     */
    public function filter(OrderCollection $orders, string $name): void
    {
        foreach ($this->configRepository->getOrderChannels() as $channel) {
            if (mb_strtolower($channel['name']) === mb_strtolower(trim($name))) {
                [$column, $condition] = $this->condition($channel);
                $orders->addFieldToFilter('main_table.' . $column, $condition);

                return;
            }
        }

        throw new \InvalidArgumentException(
            'Unknown channel: ' . $name . '. Channels of this store: ' . (implode(', ', $this->names()) ?: 'none')
        );
    }

    /**
     * What recognises an order of the channel, as a column of the order and its condition.
     *
     * @param array{name: string, source: string, field: string, value: string} $channel
     * @return array{0: string, 1: array<string, mixed>}
     * @throws \InvalidArgumentException When the channel names something this store does not have
     */
    public function condition(array $channel): array
    {
        $value = $channel['value'];

        return match ($channel['source']) {
            self::BY_CUSTOMER_GROUP => [
                'customer_group_id',
                ['eq' => $this->idOf('customer_group', 'customer_group_id', 'customer_group_code', $value)],
            ],
            self::BY_STORE_VIEW => ['store_id', ['eq' => $this->idOf('store', 'store_id', 'code', $value)]],
            self::BY_PAYMENT_METHOD => [
                'entity_id',
                ['in' => $this->resourceConnection->getConnection()->select()
                    ->from($this->resourceConnection->getTableName('sales_order_payment'), 'parent_id')
                    ->where('method = ?', $this->paymentMethod($value))],
            ],
            self::BY_ORDER_FIELD => [$this->orderColumn($channel['field']), ['eq' => $value]],
            default => throw new \InvalidArgumentException('Unknown way to recognise a channel: ' . $channel['source']),
        };
    }

    private function idOf(string $table, string $idColumn, string $codeColumn, string $code): int
    {
        $connection = $this->resourceConnection->getConnection();
        $id = $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName($table), $idColumn)
                ->where($codeColumn . ' = ?', $code)
        );
        if ($id === false) {
            throw new \InvalidArgumentException(
                'This store has no ' . str_replace('_', ' ', $table) . ' called "' . $code . '"'
            );
        }

        return (int)$id;
    }

    /**
     * A method the store knows, or one that orders were paid with before its module was removed
     */
    private function paymentMethod(string $code): string
    {
        if (isset($this->paymentHelper->getPaymentMethods()[$code])) {
            return $code;
        }

        $connection = $this->resourceConnection->getConnection();
        $used = $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('sales_order_payment'), 'entity_id')
                ->where('method = ?', $code)
                ->limit(1)
        );
        if ($used === false) {
            throw new \InvalidArgumentException('This store has no payment method with code "' . $code . '"');
        }

        return $code;
    }

    private function orderColumn(string $field): string
    {
        $table = $this->resourceConnection->getTableName('sales_order');
        if (!isset($this->resourceConnection->getConnection()->describeTable($table)[$field])) {
            throw new \InvalidArgumentException('An order has no field called "' . $field . '"');
        }

        return $field;
    }
}
