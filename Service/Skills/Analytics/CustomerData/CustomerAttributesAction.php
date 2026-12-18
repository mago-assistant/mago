<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\CustomerData;

use MagoAssistant\Mago\Api\InternalApiClientInterface;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;

/**
 * The settings a store keeps on a customer in attributes of its own, such as "Purchase order number required".
 */
class CustomerAttributesAction implements ActionInterface
{
    private const CUSTOMER_TOKEN = 'customer';
    private const MAX_MATCHES = 20;
    /** Goes with every answer: from the instructions alone the model reported a hidden attribute as empty */
    private const NOTE = 'Only the attributes in labels were read. Asked about anything else, say that you are not '
        . 'allowed to read it or that it does not exist; never say that it is empty or not saved. Numbers are '
        . 'stored without a unit: give them as they are, without a currency. Always name '
        . 'the customer as "customer" followed by the customer_id token: it tells the administrator whose '
        . 'attributes these are, and it is what a follow-up question has to pass as customer.';
    private const NEWEST_FIRST = [['field' => 'created_at', 'direction' => 'DESC']];

    public function __construct(
        private readonly InternalApiClientInterface $apiClient,
        private readonly SecureAdminUrl $secureAdminUrl,
        private readonly CustomAttributes $customAttributes,
        private readonly ConversationVault $vault
    ) {
    }

    public function getName(): string
    {
        return 'customer_attributes';
    }

    public function getDescription(): string
    {
        $readable = $this->customAttributes->getReadable();
        if ($readable === []) {
            return 'Read or search the store\'s own extra customer attributes. There are none the assistant may '
                . 'read in this store, so say so instead of calling it';
        }

        $attributes = array_map(
            static fn (CustomAttribute $attribute): string => $attribute->code . ' "' . $attribute->label . '"',
            array_values($readable)
        );

        return 'The store\'s own extra customer attributes. With customer: read them for one customer, found with '
            . 'lookup_customer first. With filter_attribute and value: find or count the customers that have that '
            . 'value, such as the customer with a relation code or debtor number; lookup_customer does not search '
            . 'these. Available: ' . implode(', ', $attributes);
    }

    public function getParameterSchema(): array
    {
        return [
            'customer' => [
                'type' => 'string',
                'description' => 'For customer_attributes to read one customer: the customer id token exactly as '
                    . 'lookup_customer returned it in entity_id, or a search by filter_attribute in customer_id. '
                    . 'Never a number: without the token, or when the administrator typed an id, search first.',
            ],
            'attributes' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'Attribute codes for customer_attributes to read. Leave out to read all of one '
                    . 'customer; a search returns only the attributes named here.',
            ],
            'filter_attribute' => [
                'type' => 'string',
                'description' => 'Attribute code for customer_attributes to search customers by, together with value.',
            ],
            'value' => [
                'type' => 'string',
                'description' => 'The whole value filter_attribute must have: the code or number as the administrator '
                    . 'gave it, Yes or No, or the name of an option.',
            ],
        ];
    }

    public function getAclResource(): ?string
    {
        return null;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * One rule per attribute code; a code without a rule is dropped by the filter.
     */
    public function getFieldClassification(): array
    {
        $rules = array_map(
            static fn (CustomAttribute $attribute): array => $attribute->classificationRule(),
            $this->customAttributes->getAll()
        );

        return [
            'customer_id' => [PiiClass::TOKENISE, self::CUSTOMER_TOKEN],
            'admin_url' => [PiiClass::TOKENISE, 'url'],
            'attribute' => [PiiClass::PUBLIC],
            'label' => [PiiClass::PUBLIC],
            'searched_by' => [PiiClass::PUBLIC],
            'note' => [PiiClass::PUBLIC],
            'total_count' => [PiiClass::PUBLIC],
            'is_partial' => [PiiClass::PUBLIC],
        ] + $rules;
    }

    public function getInstructions(): string
    {
        return '"attributes" holds the value per attribute code and "labels" the name of each, use that name in '
            . 'your answer. null means no value is saved for this customer: say that, do not read it as No. A '
            . 'value that is a token such as mago://attribute_1 is shown to the administrator as the real '
            . 'value, so copy it exactly. When the administrator asks for something that is not in "labels", '
            . 'say that you cannot read it, also when you answer the rest of the question; never give another '
            . 'attribute\'s value for it. You can only read these attributes, not change them. A search returns '
            . 'the number of customers and their ids, with only the attributes you name in attributes, the '
            . 'newest ' . self::MAX_MATCHES . ' when is_partial is true. For a follow-up question about a '
            . 'customer found this way, pass its customer_id as customer. Use lookup_customer with an id when the administrator wants to know who it is. Say which attribute you searched, with '
            . 'the name in searched_by, above all when nothing was found: the administrator may have meant '
            . 'another one. A customer for whom nothing was saved is not in the result, also not when searching '
            . 'for No: mention that when you report a number of customers with No.';
    }

    public function execute(array $params, int $adminUserId): array
    {
        if (!$adminUserId) {
            return ['error' => 'Admin user context is required'];
        }

        $readable = $this->customAttributes->getReadable();
        if ($readable === []) {
            return ['error' => 'This store has no extra customer attributes the assistant may read.'];
        }

        // Some models fill in every parameter, so a filter that cannot be used does not stand in the way
        $filterAttribute = $this->textParam($params, 'filter_attribute');
        $isRead = $filterAttribute === ''
            || ($this->textParam($params, 'customer') !== ''
                && (!isset($readable[$filterAttribute]) || $this->textParam($params, 'value') === ''));

        return $isRead
            ? $this->read($params, $readable, $adminUserId)
            : $this->search($params, $readable, $adminUserId);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, CustomAttribute> $readable
     * @return array<string, mixed>
     */
    private function read(array $params, array $readable, int $adminUserId): array
    {
        $customerId = $this->customerId($this->textParam($params, 'customer'));
        if ($customerId === null) {
            return ['error' => 'customer is not the id token of a customer found in this conversation. Search first, '
                . 'with filter_attribute and value or with lookup_customer, and use the id token from that result.'];
        }

        $selected = $this->selectedAttributes($params, $readable);
        if ($selected === []) {
            return $this->notReadable($readable);
        }

        $customer = $this->apiClient->get('customers/' . $customerId, [], $adminUserId);
        if (isset($customer['error'])) {
            return ['error' => $customer['error']];
        }

        return [
            'customer_id' => $customerId,
            'attributes' => $this->valuesOf($customer, $selected),
            'labels' => $this->labelsOf($selected),
            'admin_url' => $this->customerUrl($customerId),
            'note' => self::NOTE,
        ];
    }

    /**
     * Only a customer this conversation has found: without the token at hand the model made up a number, and the
     * answer was about somebody else. A token that does not exist is a garbled one, which is no problem as long
     * as there is only one customer it can stand for.
     */
    private function customerId(string $customer): ?int
    {
        $found = $this->vault->valuesOfType(self::CUSTOMER_TOKEN);
        // The model names a garbled customer token after the token type or after lookup_customer's entity_id
        if (preg_match('#^mago://(?:customer|entity_id)_#', $customer) === 1 && count($found) === 1) {
            return (int)$found[0];
        }

        return in_array($customer, $found, true) ? (int)$customer : null;
    }

    /**
     * The value is matched here, so for a masked attribute the provider learns only which customer ids match.
     *
     * @param array<string, mixed> $params
     * @param array<string, CustomAttribute> $readable
     * @return array<string, mixed>
     */
    private function search(array $params, array $readable, int $adminUserId): array
    {
        $attribute = $readable[$this->textParam($params, 'filter_attribute')] ?? null;
        if ($attribute === null) {
            return $this->notReadable($readable);
        }

        $value = $this->textParam($params, 'value');
        if ($value === '') {
            return ['error' => 'value is required to search by filter_attribute.'];
        }

        if (!$attribute->isSearchable()) {
            return ['error' => 'Customers cannot be searched by this attribute: it is masked, and searching it '
                . 'for each of its values would reveal them. Ask the administrator for the customer instead.'];
        }

        $filter = $attribute->searchFilter($value);
        if ($filter === null) {
            return ['error' => $this->unknownValue($attribute)];
        }

        $result = $this->apiClient->get(
            'customers/search',
            $this->apiClient->buildSearchCriteria([$filter], self::MAX_MATCHES, 1, self::NEWEST_FIRST),
            $adminUserId
        );
        if (isset($result['error'])) {
            return ['error' => $result['error']];
        }

        $customers = $result['items'] ?? [];
        $total = (int)($result['total_count'] ?? count($customers));
        // Only what was asked for: a search for a relation code must not hand over everything else known
        $selected = $this->requestedCodes($params) !== [] ? $this->selectedAttributes($params, $readable) : [];

        return [
            'searched_by' => $attribute->label,
            'total_count' => $total,
            'is_partial' => $total > count($customers),
            'customers' => array_map(fn (array $customer): array => array_filter([
                'customer_id' => (int)$customer['id'],
                'attributes' => $this->valuesOf($customer, $selected),
                'admin_url' => $this->customerUrl((int)$customer['id']),
            ]), $customers),
            'labels' => $this->labelsOf($selected),
            'note' => self::NOTE,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<string>
     */
    private function requestedCodes(array $params): array
    {
        return array_values(array_unique(array_filter((array)($params['attributes'] ?? []), is_string(...))));
    }

    /**
     * The requested attributes that may be read, or all of them when none were named
     *
     * @param array<string, mixed> $params
     * @param array<string, CustomAttribute> $readable
     * @return array<string, CustomAttribute>
     */
    private function selectedAttributes(array $params, array $readable): array
    {
        $requested = $this->requestedCodes($params);

        return $requested === [] ? $readable : array_intersect_key($readable, array_flip($requested));
    }

    /**
     * @param array<string, mixed> $customer
     * @param array<string, CustomAttribute> $selected
     * @return array<string, string|null>
     */
    private function valuesOf(array $customer, array $selected): array
    {
        $stored = array_column($customer['custom_attributes'] ?? [], 'value', 'attribute_code');

        return array_map(
            static fn (CustomAttribute $attribute): ?string => $attribute->format($stored[$attribute->code] ?? null),
            $selected
        );
    }

    /**
     * @param array<string, CustomAttribute> $selected
     * @return list<array{attribute: string, label: string}>
     */
    private function labelsOf(array $selected): array
    {
        return array_map(
            static fn (CustomAttribute $attribute): array => [
                'attribute' => $attribute->code,
                'label' => $attribute->label,
            ],
            array_values($selected)
        );
    }

    private function unknownValue(CustomAttribute $attribute): string
    {
        $expected = match ($attribute->kind) {
            AttributeKind::Boolean => 'Yes or No',
            AttributeKind::Number => 'a number',
            // Only a readable option attribute is searchable, so its options may be listed
            default => 'one of: ' . implode(', ', $attribute->options),
        };

        return 'This attribute cannot have that value. It takes ' . $expected . '.';
    }

    /**
     * @param array<string, CustomAttribute> $readable
     * @return array{error: string}
     */
    private function notReadable(array $readable): array
    {
        return ['error' => 'Not every requested attribute exists or may be read. Available: '
            . implode(', ', array_keys($readable))];
    }

    private function customerUrl(int $customerId): string
    {
        return $this->secureAdminUrl->getUrl('customer/index/edit', ['id' => $customerId]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function textParam(array $params, string $name): string
    {
        return is_scalar($params[$name] ?? null) ? trim((string)$params[$name]) : '';
    }
}
