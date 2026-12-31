<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Marketing\CouponManager;

use MagoAssistant\Mago\Service\Skills\Marketing\CouponManager\CreateRuleAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInternalApiClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CreateRuleActionTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeInternalApiClient $apiClient;

    protected function setUp(): void
    {
        $this->apiClient = (new FakeInternalApiClient())
            ->withResponse(FakeInternalApiClient::POST, 'salesRules', ['rule_id' => 12]);
    }

    private function action(): CreateRuleAction
    {
        return RuleTargetFixture::createAction($this->apiClient);
    }

    private function create(array $params): array
    {
        return $this->action()->execute($params + ['name' => 'Spring sale'], self::ADMIN_USER_ID);
    }

    /**
     * A rejected amount must never reach the create call, not just return an error alongside it.
     */
    private function assertNoRuleIsCreated(): void
    {
        self::assertSame([], $this->apiClient->callsOf(FakeInternalApiClient::POST));
    }

    private function assertOneRuleIsCreated(): void
    {
        self::assertCount(1, $this->postsTo('salesRules'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function postsTo(string $endpoint): array
    {
        return array_values(array_filter(
            $this->apiClient->callsOf(FakeInternalApiClient::POST),
            static fn (array $call): bool => $call['endpoint'] === $endpoint
        ));
    }

    #[Test]
    public function aPercentageOverOneHundredIsRejected(): void
    {
        $result = $this->create(['discount_type' => 'percent', 'discount_amount' => 500]);

        self::assertSame(
            'discount_amount must be between 0 and 100 for a percentage discount',
            $result['error'] ?? null
        );
        $this->assertNoRuleIsCreated();
    }

    /**
     * A negative amount raises the grand total instead of discounting it, so no type accepts one.
     *
     * @return array<string,array{0:string}>
     */
    public static function discountTypes(): array
    {
        return [
            'percent' => ['percent'],
            'fixed' => ['fixed'],
            'free_shipping' => ['free_shipping'],
        ];
    }

    #[Test]
    #[DataProvider('discountTypes')]
    public function aNegativeAmountIsRejectedForEveryType(string $discountType): void
    {
        $result = $this->create(['discount_type' => $discountType, 'discount_amount' => -10]);

        self::assertSame('discount_amount must be 0 or greater', $result['error'] ?? null);
        $this->assertNoRuleIsCreated();
    }

    /**
     * Magento's own form accepts zero (validate-zero-or-greater), so this does too: the bound is
     * stricter than the screen only where the screen's own clamp would otherwise hide a mistake.
     */
    #[Test]
    public function zeroPercentIsStillAllowedAsMagentoAllowsIt(): void
    {
        $result = $this->create(['discount_type' => 'percent', 'discount_amount' => 0]);

        self::assertArrayNotHasKey('error', $result);
        $this->assertOneRuleIsCreated();
    }

    /**
     * Saved as a percentage, an unknown type would slip past a guardrail that checks for "percent"
     *
     * @return array<string,array{0:string}>
     */
    public static function unknownDiscountTypes(): array
    {
        return [
            'Magento action' => ['by_percent'],
            'synonym' => ['percentage'],
            'other case' => ['Percent'],
            'empty' => [''],
        ];
    }

    #[Test]
    #[DataProvider('unknownDiscountTypes')]
    public function anUnknownDiscountTypeIsRefused(string $discountType): void
    {
        $result = $this->create(['discount_type' => $discountType, 'discount_amount' => 20]);

        self::assertStringStartsWith('Unknown discount_type', (string)($result['error'] ?? ''));
        $this->assertNoRuleIsCreated();
    }

    #[Test]
    public function aRuleWithoutADiscountTypeIsAPercentage(): void
    {
        $result = $this->create(['discount_amount' => 500]);

        self::assertSame(
            'discount_amount must be between 0 and 100 for a percentage discount',
            $result['error'] ?? null
        );
        self::assertSame('percent', $this->create(['discount_amount' => 20])['discount_type']);
    }

    #[Test]
    public function oneHundredPercentOffIsStillAllowed(): void
    {
        $result = $this->create(['discount_type' => 'percent', 'discount_amount' => 100]);

        self::assertArrayNotHasKey('error', $result);
        self::assertSame(12, $result['rule_id']);
        $this->assertOneRuleIsCreated();
    }

    /**
     * free_shipping maps to by_percent but overwrites discount_amount with 0, so whatever amount
     * came in is never spent as a percentage and must not be bounded.
     */
    #[Test]
    public function freeShippingIsNotBoundedByThePercentageRange(): void
    {
        $result = $this->create(['discount_type' => 'free_shipping', 'discount_amount' => 0]);

        self::assertArrayNotHasKey('error', $result);
        $this->assertOneRuleIsCreated();
    }

    #[Test]
    public function aFixedAmountIsNotBoundedByThePercentageRange(): void
    {
        $result = $this->create(['discount_type' => 'fixed', 'discount_amount' => 500]);

        self::assertArrayNotHasKey('error', $result);
        $this->assertOneRuleIsCreated();
    }

    #[Test]
    public function theParameterSchemaNamesTheBound(): void
    {
        $description = $this->action()->getParameterSchema()['discount_amount']['description'];

        self::assertStringContainsString('0 or greater', $description);
        self::assertStringContainsString('at most 100', $description);
    }

    #[Test]
    public function itCautionsThatARuleWithoutACouponTakesItsDiscountOffEveryCart(): void
    {
        $cautions = $this->action()->getCautions(['discount_type' => 'percent', 'discount_amount' => 100], self::ADMIN_USER_ID);

        self::assertSame('Takes 100% off every cart, automatically and without a coupon.', $cautions[0]);
    }

    #[Test]
    public function itNamesTheCouponARuleNeeds(): void
    {
        $cautions = $this->action()->getCautions(
            ['discount_type' => 'fixed', 'discount_amount' => 5, 'coupon_code' => 'SUMMER'],
            self::ADMIN_USER_ID
        );

        self::assertSame('Takes 5 off each item in carts that use coupon SUMMER.', $cautions[0]);
    }

    #[Test]
    public function itCautionsAboutFreeShippingOnEveryCart(): void
    {
        $cautions = $this->action()->getCautions(['discount_type' => 'free_shipping'], self::ADMIN_USER_ID);

        self::assertSame('Gives free shipping on every cart, automatically and without a coupon.', $cautions[0]);
    }

    #[Test]
    public function itCautionsThatARuleWithoutGroupsReachesGuests(): void
    {
        $cautions = $this->action()->getCautions(['discount_type' => 'percent', 'discount_amount' => 10], self::ADMIN_USER_ID);

        self::assertContains('Applies to every customer group, guests (NOT LOGGED IN) included.', $cautions);
    }

    #[Test]
    public function itCautionsAboutTheGroupsARuleIsGiven(): void
    {
        $cautions = $this->action()->getCautions(
            ['discount_type' => 'percent', 'discount_amount' => 10, 'customer_group_ids' => [2]],
            self::ADMIN_USER_ID
        );

        self::assertContains('Applies to customer group group 2.', $cautions);
    }

    #[Test]
    public function itTreatsCouponCodeZeroAsACouponOnTheCard(): void
    {
        $cautions = $this->action()->getCautions(
            ['discount_type' => 'percent', 'discount_amount' => 100, 'coupon_code' => '0'],
            self::ADMIN_USER_ID
        );

        self::assertSame('Takes 100% off carts that use coupon 0.', $cautions[0]);
    }

    #[Test]
    public function itSavesCouponCodeZeroAsACouponRuleLikeTheCardSays(): void
    {
        $this->create(['discount_type' => 'percent', 'discount_amount' => 100, 'coupon_code' => '0']);

        $rule = $this->postsTo('salesRules')[0]['payload']['rule'];
        $coupon = $this->postsTo('coupons')[0]['payload']['coupon'];
        self::assertSame([2, '0'], [$rule['coupon_type'], $coupon['code']]);
    }

    #[Test]
    public function itSavesTheCouponCodeAsThePrimaryCouponOfTheNewRule(): void
    {
        $result = $this->create(['discount_type' => 'percent', 'discount_amount' => 20, 'coupon_code' => 'TESTALL']);

        $rule = $this->postsTo('salesRules')[0]['payload']['rule'];
        $coupon = $this->postsTo('coupons')[0]['payload']['coupon'];
        self::assertArrayNotHasKey('coupon_code', $rule);
        self::assertSame(['rule_id' => 12, 'code' => 'TESTALL', 'is_primary' => true], [
            'rule_id' => $coupon['rule_id'],
            'code' => $coupon['code'],
            'is_primary' => $coupon['is_primary'],
        ]);
        self::assertSame('TESTALL', $result['coupon_code']);
    }

    #[Test]
    public function itDeletesTheRuleAgainWhenItsCouponCannotBeSaved(): void
    {
        $this->apiClient->withResponse(FakeInternalApiClient::POST, 'coupons', ['error' => 'Coupon code already exists']);

        $result = $this->create(['discount_type' => 'percent', 'discount_amount' => 20, 'coupon_code' => 'TESTALL']);

        self::assertStringContainsString('Coupon code already exists', $result['error']);
        self::assertSame(['salesRules/12'], array_column($this->apiClient->callsOf(FakeInternalApiClient::DELETE), 'endpoint'));
    }

    #[Test]
    public function aRuleWithoutACouponCreatesNoCoupon(): void
    {
        $this->create(['discount_type' => 'percent', 'discount_amount' => 20]);

        self::assertSame([], $this->postsTo('coupons'));
    }

    #[Test]
    public function itCallsOutGuestsInACommaListOfGroups(): void
    {
        $cautions = $this->action()->getCautions(
            ['discount_type' => 'percent', 'discount_amount' => 10, 'customer_group_ids' => '1,0'],
            self::ADMIN_USER_ID
        );

        self::assertContains('Applies to customer groups group 1, group 0, so guests get it too.', $cautions);
    }

    #[Test]
    public function itSavesACommaListOfGroupsAsTheGroupsTheCardNamed(): void
    {
        $this->create(['discount_type' => 'percent', 'discount_amount' => 10, 'customer_group_ids' => '1,0']);

        $rule = $this->apiClient->callsOf(FakeInternalApiClient::POST)[0]['payload']['rule'];
        self::assertSame([1, 0], $rule['customer_group_ids']);
    }
}
