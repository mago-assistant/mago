<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\CustomerData;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Time\StoreTime;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;

/**
 * What the per-customer reports share: which orders count, how a customer is named, and how a row of one
 * customer crosses to the model. A total is the sum of the order grand totals, as top_spenders adds them up.
 */
class CustomerOrderTotals
{
    /**
     * A guest order has no account to add it to, so the reports cover registered customers only
     */
    public const NOTE = 'Registered customers only: guest orders are not counted. Totals are order grand totals '
        . 'including tax and shipping; canceled and closed orders are left out.';

    /**
     * The note alone did not reach the answer, so the merchant read a total without knowing guests were left out
     */
    public const INSTRUCTIONS = 'These totals cover registered customers only. Always end the answer with one short '
        . 'line saying that guest orders are not included.';

    public const CUSTOMER_FIELDS = [
        'customer_id' => [PiiClass::TOKENISE, 'customer'],
        'name' => [PiiClass::TOKENISE, 'name'],
        'email' => [PiiClass::TOKENISE, 'email'],
        'admin_url' => [PiiClass::TOKENISE, 'url'],
        'note' => [PiiClass::PUBLIC],
        'total_count' => [PiiClass::PUBLIC],
    ];

    private const EXCLUDED_STATES = ['canceled', 'closed'];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly SecureAdminUrl $secureAdminUrl,
        private readonly StoreTime $storeTime
    ) {
    }

    /**
     * The orders that count, of registered customers, as table alias "o"
     */
    public function orders(): Select
    {
        return $this->resourceConnection->getConnection()->select()
            ->from(['o' => $this->resourceConnection->getTableName('sales_order')], [])
            ->where('o.customer_id IS NOT NULL')
            ->where('o.state NOT IN (?)', self::EXCLUDED_STATES);
    }

    /**
     * Columns that name the customer of a group of orders
     *
     * @return array<string, Expression|string>
     */
    public function customerColumns(): array
    {
        return [
            'customer_id' => 'o.customer_id',
            'name' => new Expression(
                "MAX(TRIM(CONCAT(COALESCE(o.customer_firstname, ''), ' ', COALESCE(o.customer_lastname, ''))))"
            ),
            'email' => new Expression('MAX(o.customer_email)'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function customer(array $row): array
    {
        $customerId = (int)$row['customer_id'];

        return [
            'customer_id' => $customerId,
            'name' => (string)($row['name'] ?? ''),
            'email' => (string)($row['email'] ?? ''),
            'admin_url' => $this->secureAdminUrl->getUrl('customer/index/edit', ['id' => $customerId]),
        ];
    }

    /**
     * The account a customer id, its token or an email address stands for; null when there is none
     */
    public function customerId(string $customer): ?int
    {
        $customer = trim($customer);
        if (ctype_digit($customer)) {
            return (int)$customer;
        }

        if (!str_contains($customer, '@')) {
            return null;
        }

        $connection = $this->resourceConnection->getConnection();
        $id = $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('customer_entity'), 'entity_id')
                ->where('email = ?', $customer)
        );

        return $id === false ? null : (int)$id;
    }

    public function money(mixed $value): float
    {
        return round((float)$value, 2);
    }

    public function date(mixed $utc): ?string
    {
        return $utc === null ? null : $this->storeTime->toLocal((string)$utc);
    }
}
