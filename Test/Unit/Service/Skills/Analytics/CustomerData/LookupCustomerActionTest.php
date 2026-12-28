<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Analytics\CustomerData;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MagoAssistant\Mago\Service\Skills\Analytics\CustomerData\LookupCustomerAction;
use MagoAssistant\Mago\Service\Time\StoreTime;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInternalApiClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class LookupCustomerActionTest extends TestCase
{
    private const ADMIN_USER_ID = 7;
    private const CUSTOMER = [
        'id' => 52,
        'firstname' => 'Sanne',
        'middlename' => 'J.',
        'lastname' => 'de Vries',
        'email' => 's@example.test',
    ];

    private ?FakeInternalApiClient $apiClient = null;

    #[Test]
    public function itMatchesEveryWordOfAFullNameAgainstAnyNameField(): void
    {
        $result = $this->lookup('Sanne  de Vries');

        $payload = $this->onlyCall();
        foreach (['Sanne', 'de', 'Vries'] as $group => $word) {
            foreach (['firstname', 'middlename', 'lastname'] as $index => $field) {
                $prefix = "searchCriteria[filter_groups][$group][filters][$index]";
                self::assertSame($field, $payload[$prefix . '[field]']);
                self::assertSame('%' . $word . '%', $payload[$prefix . '[value]']);
                self::assertSame('like', $payload[$prefix . '[conditionType]']);
            }
        }
        self::assertArrayNotHasKey('searchCriteria[filter_groups][3][filters][0][field]', $payload);
        self::assertSame(52, $result['results'][0]['entity_id']);
        self::assertSame('Sanne J. de Vries', $result['results'][0]['name']);
    }

    /**
     * In B2B the admin names the company. It is on the customer's addresses, which the customer search cannot
     * filter on, so a word also matches the ids of the customers with that word in the company of an address.
     */
    #[Test]
    public function aWordAlsoMatchesTheCompanyOfAnyOfTheCustomersAddresses(): void
    {
        $this->lookup('Groothandel Vries', companyMatches: ['%Groothandel%' => ['52', '60']]);

        $payload = $this->onlyCall();
        $company = 'searchCriteria[filter_groups][0][filters][3]';
        self::assertSame('entity_id', $payload[$company . '[field]']);
        self::assertSame('52,60', $payload[$company . '[value]']);
        self::assertSame('in', $payload[$company . '[conditionType]']);
        self::assertArrayNotHasKey('searchCriteria[filter_groups][1][filters][3][field]', $payload);
    }

    #[Test]
    public function itReturnsTheCompanyOfTheDefaultBillingAddress(): void
    {
        $customer = self::CUSTOMER + ['addresses' => [
            ['company' => 'Shipping Depot', 'city' => 'Utrecht'],
            ['company' => 'Vries Groothandel B.V.', 'city' => 'Zwolle', 'default_billing' => true],
        ]];

        $result = $this->lookup('Vries', [$customer]);

        self::assertSame('Vries Groothandel B.V.', $result['results'][0]['company']);
        self::assertSame('Zwolle', $result['results'][0]['city']);
    }

    #[Test]
    public function aMissDoesNotPointToAGuestOrderBeforeTheOrdersWereChecked(): void
    {
        $note = $this->lookup('Nergenshandel', [])['note'];

        self::assertStringContainsString('offer to search the orders for it', $note);
        self::assertStringContainsString('Do not guess why there is no account', $note);
        self::assertStringNotContainsString('guest', $this->action()->getDescription());
    }

    #[Test]
    public function itTreatsLikeWildcardsAsLiteralCharacters(): void
    {
        $this->lookup('100%_off');

        self::assertSame('%100\\%\\_off%', $this->onlyCall()['searchCriteria[filter_groups][0][filters][0][value]']);
    }

    #[Test]
    public function itSplitsOnCommasAndDropsTheDotAfterAnInitial(): void
    {
        $this->lookup('Dekker, H.');

        $payload = $this->onlyCall();
        self::assertSame('%Dekker%', $payload['searchCriteria[filter_groups][0][filters][0][value]']);
        self::assertSame('%H%', $payload['searchCriteria[filter_groups][1][filters][0][value]']);
        self::assertArrayNotHasKey('searchCriteria[filter_groups][2][filters][0][field]', $payload);
    }

    #[Test]
    public function itSearchesASingleNameInOneCall(): void
    {
        $this->lookup('Vries');

        $payload = $this->onlyCall();
        self::assertSame('lastname', $payload['searchCriteria[filter_groups][0][filters][2][field]']);
        self::assertArrayNotHasKey('searchCriteria[filter_groups][1][filters][0][field]', $payload);
    }

    #[Test]
    public function itCapsTheNumberOfWords(): void
    {
        $this->lookup('a b c d e f g');

        $payload = $this->onlyCall();
        self::assertArrayHasKey('searchCriteria[filter_groups][4][filters][0][field]', $payload);
        self::assertArrayNotHasKey('searchCriteria[filter_groups][5][filters][0][field]', $payload);
    }

    #[Test]
    public function itLooksUpAnIdByEntityId(): void
    {
        $this->lookup(' 52 ');

        $payload = $this->onlyCall();
        self::assertSame('entity_id', $payload['searchCriteria[filter_groups][0][filters][0][field]']);
        self::assertSame('52', $payload['searchCriteria[filter_groups][0][filters][0][value]']);
        self::assertSame('eq', $payload['searchCriteria[filter_groups][0][filters][0][conditionType]']);
    }

    #[Test]
    public function itLooksUpAnIdSentAsANumberByEntityId(): void
    {
        $this->lookup(52);

        $payload = $this->onlyCall();
        self::assertSame('entity_id', $payload['searchCriteria[filter_groups][0][filters][0][field]']);
        self::assertSame('52', $payload['searchCriteria[filter_groups][0][filters][0][value]']);
    }

    #[Test]
    public function itLooksUpAnEmailAddressByEmail(): void
    {
        $this->lookup('s@example.test');

        $payload = $this->onlyCall();
        self::assertSame('email', $payload['searchCriteria[filter_groups][0][filters][0][field]']);
        self::assertArrayNotHasKey('searchCriteria[filter_groups][0][filters][1][field]', $payload);
    }

    #[Test]
    public function itReportsNoMatchWithAnEmptyList(): void
    {
        $result = $this->lookup('Nobody Here', []);

        self::assertSame([], $result['results']);
        self::assertCount(1, $this->apiClient->callsOf(FakeInternalApiClient::GET));
    }

    #[Test]
    #[DataProvider('searchesWithoutSearchableTerm')]
    public function itAsksForASearchWithoutQueryingWhenSearchHasNothingToMatch(string $search): void
    {
        $result = $this->lookup($search);

        self::assertSame(['error' => 'search parameter is required for lookup_customer'], $result);
        self::assertSame([], $this->apiClient->callsOf(FakeInternalApiClient::GET));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function searchesWithoutSearchableTerm(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'dot' => ['.'],
            'comma' => [','],
            'dots and commas' => ['., .'],
            'ellipsis' => ['...'],
            'at sign' => ['@'],
            'at sign with dots' => [' @. '],
        ];
    }

    #[Test]
    public function itSearchesAnEmailDomain(): void
    {
        $this->lookup('@example.test');

        self::assertSame('%@example.test%', $this->onlyCall()['searchCriteria[filter_groups][0][filters][0][value]']);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function lookup(string|int $search, array $items = [self::CUSTOMER], array $companyMatches = []): array
    {
        $this->apiClient = (new FakeInternalApiClient())
            ->withResponseForEvery(FakeInternalApiClient::GET, ['items' => $items, 'total_count' => count($items)]);

        return $this->action($companyMatches)->execute(['search' => $search], self::ADMIN_USER_ID);
    }

    /**
     * @param array<string, list<string>> $companyMatches LIKE pattern => ids of the customers whose address matches
     */
    private function action(array $companyMatches = []): LookupCustomerAction
    {
        $adminUrl = $this->createStub(SecureAdminUrl::class);
        $adminUrl->method('getUrl')->willReturn('http://example.test/admin/customer/52');

        $pattern = '';
        $select = $this->createStub(Select::class);
        $select->method('distinct')->willReturnSelf();
        $select->method('from')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, string $value) use (&$pattern, $select): Select {
                $pattern = $value;

                return $select;
            }
        );
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturnCallback(
            static function () use (&$pattern, $companyMatches): array {
                return $companyMatches[$pattern] ?? [];
            }
        );
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        return new LookupCustomerAction(
            $this->apiClient ?? new FakeInternalApiClient(),
            $adminUrl,
            new StoreTime($this->createStub(TimezoneInterface::class)),
            $resourceConnection
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyCall(): array
    {
        $calls = $this->apiClient->callsOf(FakeInternalApiClient::GET);
        self::assertCount(1, $calls);
        self::assertSame('customers/search', $calls[0]['endpoint']);

        return $calls[0]['payload'];
    }
}
