<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Marketing\CouponManager;

use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\FindRuleTargetsAction;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\RuleConditionDescriber;
use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\RuleTargetCatalog;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInternalApiClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Issue #328: names become ids through a lookup that shows every match, so an ambiguous name
 * reaches the admin as a question instead of a guess.
 */
final class FindRuleTargetsActionTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeInternalApiClient $apiClient;

    protected function setUp(): void
    {
        $this->apiClient = RuleTargetFixture::store();
    }

    #[Test]
    public function aSharedCategoryNameComesBackAsEveryCandidateWithItsPath(): void
    {
        $this->apiClient->withResponse(FakeInternalApiClient::GET, 'categories/list', ['items' => [
            ['id' => 2, 'name' => 'Default Category', 'path' => '1/2', 'level' => 1],
            ['id' => 11, 'name' => 'Men', 'path' => '1/2/11', 'level' => 2],
            ['id' => 20, 'name' => 'Women', 'path' => '1/2/20', 'level' => 2],
            ['id' => 16, 'name' => 'Tees', 'path' => '1/2/11/16', 'level' => 3],
            ['id' => 25, 'name' => 'Tees', 'path' => '1/2/20/25', 'level' => 3],
        ]]);

        $result = $this->find(['target' => 'category', 'query' => 'Tees']);

        $tees = array_values(array_filter($result['categories'], static fn (array $c): bool => $c['name'] === 'Tees'));
        self::assertSame([
            ['id' => 16, 'name' => 'Tees', 'path' => 'Default Category > Men > Tees'],
            ['id' => 25, 'name' => 'Tees', 'path' => 'Default Category > Women > Tees'],
        ], $tees);
    }

    #[Test]
    public function itListsTheOptionsOfAnAttributeMatchingTheQuery(): void
    {
        $result = $this->find(['target' => 'attribute_option', 'attribute_code' => 'brand', 'query' => 'hik']);

        self::assertSame([['id' => RuleTargetFixture::HIKVISION, 'label' => 'Hikvision']], $result['options']);
        self::assertTrue($result['attribute']['is_used_for_promo_rules']);
    }

    #[Test]
    public function itOnlySearchesAttributesUsedForPromoRules(): void
    {
        $this->find(['target' => 'attribute', 'query' => 'brand']);

        $call = $this->apiClient->callsOf(FakeInternalApiClient::GET)[0];
        self::assertSame('products/attributes', $call['endpoint']);
        self::assertSame('is_used_for_promo_rules', $call['payload']['searchCriteria[filter_groups][0][filters][0][field]']);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: string}>
     */
    public static function lookupsARoleMayNotRun(): array
    {
        return [
            'promo attributes' => ['products/attributes', ['target' => 'attribute', 'query' => 'brand'], 'product attributes'],
            'categories' => ['categories/list', ['target' => 'category', 'query' => 'Tees'], 'categories'],
            'attribute options' => [
                'products/attributes/brand',
                ['target' => 'attribute_option', 'attribute_code' => 'brand'],
                'product attribute brand',
            ],
        ];
    }

    /**
     * Review on PR #370: read as an empty result, a missing ACL resource made the model say the
     * category or attribute does not exist.
     */
    #[Test]
    #[DataProvider('lookupsARoleMayNotRun')]
    public function aLookupTheRoleMayNotRunSaysWhy(string $endpoint, array $params, string $what): void
    {
        $this->apiClient->withResponse(FakeInternalApiClient::GET, $endpoint, ['error' => 'Not authorized.']);

        self::assertSame(['error' => 'Could not read ' . $what . ': Not authorized.'], $this->find($params));
    }

    #[Test]
    public function anAttributeCodeThatIsNotACodeNeverReachesTheRestPath(): void
    {
        $result = $this->find(['target' => 'attribute_option', 'attribute_code' => '../store']);

        self::assertStringStartsWith('attribute_code for target "attribute_option" must be', $result['error'] ?? '');
        self::assertSame([], $this->apiClient->calls());
    }

    /**
     * Review on PR #370: a card with several categories asked REST for the same categories again.
     */
    #[Test]
    public function categoriesAreReadOncePerRequest(): void
    {
        $catalog = new RuleTargetCatalog($this->apiClient);

        $catalog->categoryPaths([16, 25], self::ADMIN_USER_ID);
        $catalog->categoryPaths([16], self::ADMIN_USER_ID);
        $catalog->categoriesNamed('Tees', self::ADMIN_USER_ID);
        $catalog->categoriesNamed('Tees', self::ADMIN_USER_ID);

        self::assertCount(3, $this->apiClient->callsOf(FakeInternalApiClient::GET));
    }

    #[Test]
    public function anUnknownTargetIsAnError(): void
    {
        self::assertSame(
            'target must be one of: category, attribute, attribute_option',
            $this->find(['target' => 'customer'])['error'] ?? null
        );
    }

    #[Test]
    public function aCategoryThatNoLongerExistsIsSaidOnTheCard(): void
    {
        $describer = new RuleConditionDescriber(new RuleTargetCatalog($this->apiClient));

        $line = $describer->describeActions(
            ['rules' => [['attribute' => 'category_ids', 'operator' => 'in', 'value' => [404]]]],
            self::ADMIN_USER_ID
        );

        self::assertSame('Discounts only items where category is category 404 (not found).', $line);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function find(array $params): array
    {
        return (new FindRuleTargetsAction(new RuleTargetCatalog($this->apiClient)))
            ->execute($params, self::ADMIN_USER_ID);
    }
}
