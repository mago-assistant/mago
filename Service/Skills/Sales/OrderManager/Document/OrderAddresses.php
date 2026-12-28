<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Sales\OrderManager\Document;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;

/**
 * The billing and shipping company and address of one order, as entered at the checkout
 */
class OrderAddresses
{
    private const TYPES = ['billing', 'shipping'];

    /**
     * The address is masked; the company follows Readable Company Names; the country stays public, like it does
     * for a customer.
     */
    public const FIELD_CLASSIFICATION = [
        'billing_company' => [PiiClass::TOKENISE, PrivacyFilter::COMPANY_TOKEN_TYPE],
        'billing_street' => [PiiClass::TOKENISE, 'street'],
        'billing_postcode' => [PiiClass::TOKENISE, 'postcode'],
        'billing_city' => [PiiClass::TOKENISE, 'city'],
        'billing_country' => [PiiClass::PUBLIC],
        'shipping_company' => [PiiClass::TOKENISE, PrivacyFilter::COMPANY_TOKEN_TYPE],
        'shipping_street' => [PiiClass::TOKENISE, 'street'],
        'shipping_postcode' => [PiiClass::TOKENISE, 'postcode'],
        'shipping_city' => [PiiClass::TOKENISE, 'city'],
        'shipping_country' => [PiiClass::PUBLIC],
    ];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * A virtual order has no shipping address, so its shipping fields are left out.
     *
     * @return array<string, string>
     */
    public function ofOrder(int $orderId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $addresses = $connection->fetchAll(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('sales_order_address'),
                    ['address_type', 'company', 'street', 'postcode', 'city', 'country_id']
                )
                ->where('parent_id = ?', $orderId)
                ->where('address_type IN (?)', self::TYPES)
        );

        $fields = [];
        foreach ($addresses as $address) {
            $type = (string)$address['address_type'];
            $fields += [
                $type . '_company' => (string)$address['company'],
                $type . '_street' => $this->street((string)$address['street']),
                $type . '_postcode' => (string)$address['postcode'],
                $type . '_city' => (string)$address['city'],
                $type . '_country' => (string)$address['country_id'],
            ];
        }

        return $fields;
    }

    /**
     * A street of more than one line is stored with a line break between the lines.
     */
    private function street(string $street): string
    {
        return implode(', ', array_filter(array_map('trim', explode("\n", $street))));
    }
}
