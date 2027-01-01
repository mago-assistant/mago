<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Guardrail;

use Magento\SalesRule\Api\Data\RuleInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;
use Magento\Framework\DataObject;
use MagoAssistant\Mago\Api\Guardrail\ActionContext;
use MagoAssistant\Mago\Api\Guardrail\GuardrailDecision;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Vendor\MagoDiscountCap\Model\DiscountCapGuardrail;

/**
 * The example module in docs/examples, so the documented guardrail keeps working
 */
final class DiscountCapExampleTest extends TestCase
{
    private const MARKETING = 7;
    private const SALES = 8;
    private const RULE_ID = 12;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../../docs/examples/Vendor_MagoDiscountCap/Model/DiscountCapGuardrail.php';
    }

    #[Test]
    public function marketingMayCreateThirtyPercentButNotThirtyOne(): void
    {
        self::assertTrue($this->decide(self::MARKETING, 'create_rule', $this->percent(30))->allowed);

        $decision = $this->decide(self::MARKETING, 'create_rule', $this->percent(31));
        self::assertFalse($decision->allowed);
        self::assertStringContainsString('at most 30% off', $decision->reason);
    }

    #[Test]
    public function aRuleWithoutADiscountTypeIsCappedAsThePercentageCreateRuleSavesIt(): void
    {
        $arguments = ['name' => 'Spring', 'discount_amount' => 50];

        self::assertFalse($this->decide(self::MARKETING, 'create_rule', $arguments)->allowed);
    }

    #[Test]
    public function anUpdateOfTheAmountAloneIsCheckedAgainstTheSavedPercentageRule(): void
    {
        $update = static fn (float $amount): array => ['rule_id' => self::RULE_ID, 'discount_amount' => $amount];

        self::assertTrue($this->decide(self::MARKETING, 'update_rule', $update(30))->allowed);
        self::assertFalse($this->decide(self::MARKETING, 'update_rule', $update(31))->allowed);
    }

    #[Test]
    public function aRoleWithoutTheCapAndOtherDiscountsAreLeftAlone(): void
    {
        self::assertTrue($this->decide(self::SALES, 'create_rule', $this->percent(50))->allowed);
        $fixed = ['discount_type' => 'fixed', 'discount_amount' => 50];
        self::assertTrue($this->decide(self::MARKETING, 'create_rule', $fixed)->allowed);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function decide(int $adminUserId, string $action, array $arguments): GuardrailDecision
    {
        $loadedId = 0;
        $user = $this->createMock(User::class);
        $user->method('getRole')->willReturnCallback(static function () use (&$loadedId): DataObject {
            return new DataObject(['role_name' => $loadedId === self::MARKETING ? 'Marketing' : 'Sales']);
        });
        $users = $this->createMock(UserFactory::class);
        $users->method('create')->willReturn($user);
        $resource = $this->createMock(UserResource::class);
        $resource->method('load')->willReturnCallback(
            static function (User $loaded, int $id) use (&$loadedId, $resource): UserResource {
                $loadedId = $id;

                return $resource;
            }
        );
        $guardrail = new DiscountCapGuardrail($users, $resource, $this->rules());

        return $guardrail->evaluate(
            new ActionContext($adminUserId, 'coupon_manager', $action, $arguments, ActionContext::PHASE_PROPOSAL)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function percent(float $amount): array
    {
        return ['name' => 'Spring', 'discount_type' => 'percent', 'discount_amount' => $amount];
    }

    private function rules(): RuleRepositoryInterface
    {
        $rule = $this->createMock(RuleInterface::class);
        $rule->method('getSimpleAction')->willReturn('by_percent');
        $rule->method('getDiscountAmount')->willReturn(20.0);
        $repository = $this->createMock(RuleRepositoryInterface::class);
        $repository->method('getById')->with(self::RULE_ID)->willReturn($rule);

        return $repository;
    }
}
