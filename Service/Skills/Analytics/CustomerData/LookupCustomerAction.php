<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Analytics\CustomerData;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\Skill\ActionInterface;
use MagoAssistant\Mago\Api\InternalApiClientInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Service\Time\StoreTime;
use MagoAssistant\Mago\Service\Skills\ResultLimit;

class LookupCustomerAction implements ActionInterface
{
    private const NAME_FIELDS = ['firstname', 'middlename', 'lastname'];
    private const MAX_NAME_WORDS = 5;

    /**
     * ponytail: a word most companies share ("B.V.", "en") would match thousands of accounts, so the company
     * match is capped; the name fields still match in full.
     */
    private const MAX_COMPANY_MATCHES = 500;
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 10;
    private const NEWEST_FIRST = [['field' => 'created_at', 'direction' => 'DESC']];
    private const SEARCH_REQUIRED = ['error' => 'search parameter is required for lookup_customer'];

    /**
     * Without it the model read an empty result as "probably a guest order", also for a company name that only
     * matches no account
     */
    private const NO_MATCH_NOTE = 'No customer account matches this name, company or email. Say only that, and '
        . 'offer to search the orders for it (order_manager list_documents with customer). Do not guess why there '
        . 'is no account.';

    public function __construct(
        private readonly InternalApiClientInterface $apiClient,
        private readonly SecureAdminUrl $secureAdminUrl,
        private readonly StoreTime $storeTime,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function getName(): string
    {
        return 'lookup_customer';
    }

    public function getDescription(): string
    {
        return 'Search the customer accounts for a name, company or email; a company matches on any of the '
            . 'customer\'s addresses. Accounts only: a question about a named person\'s or company\'s orders goes '
            . 'to order_manager list_documents with customer instead. '
            . 'lookup_customer never returns a VAT or KVK number. Asked to check a customer\'s VAT or KVK '
            . 'number, do not search the customer for it: say right away that you cannot read them from the '
            . 'customer record for privacy reasons and ask the administrator for the number.';
    }

    public function getParameterSchema(): array
    {
        return [
            'search' => [
                'type' => 'string',
                'description' => 'Customer name, company, email address or customer id to search for; for an id, '
                    . 'pass the customer id token as it came back, or the number when the administrator typed one. Required by lookup_customer '
                    . 'and used by no other action, so do not pick lookup_customer when the question '
                    . 'names nobody to search for.',
            ],
            'limit' => [
                'type' => 'integer',
                'description' => 'Number of results (default: ' . self::DEFAULT_LIMIT . ', max: ' . self::MAX_LIMIT . ')',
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

    public function getFieldClassification(): array
    {
        // Direct identifiers are tokenised, not dropped: the provider sees mago://name_1 and the
        // panel shows the admin the real value. The city is part of the address, so it is tokenised
        // too; one city always gets the same token, so "which customers are in X" still groups.
        // The country stays public.
        return [
            'admin_url' => [PiiClass::TOKENISE, 'url'],
            'entity_id' => [PiiClass::TOKENISE, 'customer'],
            'name' => [PiiClass::TOKENISE, 'name'],
            'company' => [PiiClass::TOKENISE, PrivacyFilter::COMPANY_TOKEN_TYPE],
            'email' => [PiiClass::TOKENISE, 'email'],
            'telephone' => [PiiClass::TOKENISE, 'phone'],
            'country' => [PiiClass::PUBLIC],
            'city' => [PiiClass::TOKENISE, 'city'],
            'registered' => [PiiClass::PUBLIC],
            // The miss message quotes what the admin searched for, which is a name or an address.
            // An empty results list already says "nothing found".
            'message' => [PiiClass::STRIP],
            'note' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return '';
    }

    public function execute(array $params, int $adminUserId): array
    {
        $search = is_scalar($params['search'] ?? null) ? (string)$params['search'] : '';
        if (!$this->hasSearchableTerm($search)) {
            return self::SEARCH_REQUIRED;
        }

        if (!$adminUserId) {
            return ['error' => 'Admin user context is required'];
        }

        $limit = ResultLimit::fromParams($params, self::DEFAULT_LIMIT, self::MAX_LIMIT);

        $searchParams = $this->isSingleFieldSearch($search)
            ? $this->singleFieldSearch($search, $limit)
            : $this->nameSearch($search, $limit);

        $result = $this->apiClient->get('customers/search', $searchParams, $adminUserId);

        if (isset($result['error'])) {
            return $result;
        }

        $items = $result['items'] ?? [];

        if (empty($items)) {
            return [
                'results' => [],
                'message' => 'No customers found matching "' . $search . '"',
                'note' => self::NO_MATCH_NOTE,
            ];
        }

        $customers = [];
        foreach ($items as $customer) {
            $customerId = (int)($customer['id'] ?? 0);
            $address = $this->defaultBillingAddress($customer['addresses'] ?? []);

            $customers[] = [
                'entity_id' => $customerId,
                'name' => implode(' ', array_filter([
                    $customer['firstname'] ?? '',
                    $customer['middlename'] ?? '',
                    $customer['lastname'] ?? '',
                ], static fn (mixed $part): bool => is_string($part) && trim($part) !== '')),
                'company' => $address['company'] ?? null,
                'email' => $customer['email'] ?? '',
                'country' => $address['country_id'] ?? null,
                'city' => $address['city'] ?? null,
                'telephone' => $address['telephone'] ?? null,
                'registered' => $this->storeTime->toLocal((string)($customer['created_at'] ?? '')),
                'admin_url' => $this->secureAdminUrl->getUrl('customer/index/edit', ['id' => $customerId]),
            ];
        }

        return ['results' => $customers];
    }

    /**
     * The default billing address, which is where a B2B customer keeps their company; the first address when
     * none is marked.
     *
     * @param array<int, array<string, mixed>> $addresses
     * @return array<string, mixed>
     */
    private function defaultBillingAddress(array $addresses): array
    {
        foreach ($addresses as $address) {
            if (!empty($address['default_billing'])) {
                return $address;
            }
        }

        return $addresses[0] ?? [];
    }

    /**
     * A search of only punctuation filters nothing: Magento then returns the newest customers,
     * which reads as a match. An email search of only "@" and dots matches every address.
     *
     * @param string $search
     * @return bool
     */
    private function hasSearchableTerm(string $search): bool
    {
        if (ctype_digit(trim($search))) {
            return true;
        }

        if (str_contains($search, '@')) {
            return preg_replace('/[\s,.@]+/', '', $search) !== '';
        }

        return $this->nameWords($search) !== [];
    }

    /**
     * @param string $search
     * @return bool
     */
    private function isSingleFieldSearch(string $search): bool
    {
        return ctype_digit(trim($search)) || str_contains($search, '@');
    }

    /**
     * The assistant refers to a customer by the id it was given, so the admin asks about
     * "customer 32". Searching that as a name finds nobody, which reads as "this customer does not
     * exist" for a customer we just showed them.
     *
     * @param string $search
     * @param int $limit
     * @return array<string, mixed>
     */
    private function singleFieldSearch(string $search, int $limit): array
    {
        $filter = ctype_digit(trim($search))
            ? ['field' => 'entity_id', 'value' => trim($search), 'condition_type' => 'eq']
            : [
                'field' => 'email',
                'value' => '%' . $this->likeLiteral(trim($search)) . '%',
                'condition_type' => 'like',
            ];

        return $this->apiClient->buildSearchCriteria([$filter], $limit, 1, self::NEWEST_FIRST);
    }

    /**
     * Every word has to match the first, middle or last name, or the company of one of the customer's addresses:
     * one filter group per word (groups are ANDed) holding one filter per field (filters in a group are ORed).
     * The company is on the address, which the customer search cannot filter on, so it joins the group as the
     * ids of the customers it matches. Matching the
     * whole string against one field at a time never found "Jan Jansen" or "Sanne de Vries"
     * (issue #257), and this also finds a name typed last name first. Commas and the dot after an
     * initial separate words, so "Dekker, Haimanti" and "H. Dekker" match too.
     *
     * @param string $search
     * @param int $limit
     * @return array<string, mixed>
     */
    private function nameSearch(string $search, int $limit): array
    {
        $groups = array_map(
            fn (string $word): array => array_merge(
                array_map(
                    fn (string $field): array => [
                        'field' => $field,
                        'value' => '%' . $this->likeLiteral($word) . '%',
                        'condition_type' => 'like',
                    ],
                    self::NAME_FIELDS
                ),
                $this->companyFilter($word)
            ),
            array_slice($this->nameWords($search), 0, self::MAX_NAME_WORDS)
        );

        return $this->apiClient->buildSearchCriteria($groups, $limit, 1, self::NEWEST_FIRST);
    }

    /**
     * @return list<array<string, string>> No filter when no address has this word in its company
     */
    private function companyFilter(string $word): array
    {
        $connection = $this->resourceConnection->getConnection();
        $customerIds = $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from($this->resourceConnection->getTableName('customer_address_entity'), 'parent_id')
                ->where('company LIKE ?', '%' . $this->likeLiteral($word) . '%')
                ->limit(self::MAX_COMPANY_MATCHES)
        );

        return $customerIds === []
            ? []
            : [['field' => 'entity_id', 'value' => implode(',', $customerIds), 'condition_type' => 'in']];
    }

    /**
     * @param string $search
     * @return list<string>
     */
    private function nameWords(string $search): array
    {
        $words = preg_split('/[\s,]+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(
            array_map(static fn (string $word): string => trim($word, '.'), $words),
            static fn (string $word): bool => $word !== ''
        ));
    }

    /**
     * A % or _ the admin typed is part of the name or address, not a wildcard.
     *
     * @param string $value
     * @return string
     */
    private function likeLiteral(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
