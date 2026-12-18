<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Api\InProcess;

use MagoAssistant\Mago\Service\Api\InProcess\AllRolesAclPolicy;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAclBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AllRolesAclPolicyTest extends TestCase
{
    private const PRODUCTS = 'Magento_Catalog::products';
    private const ORDERS = 'Magento_Sales::sales';

    private FakeAclBuilder $builder;
    private AllRolesAclPolicy $policy;

    protected function setUp(): void
    {
        $this->builder = new FakeAclBuilder(['10' => [self::PRODUCTS], '20' => [self::ORDERS]], [self::PRODUCTS, self::ORDERS]);
        $this->policy = new AllRolesAclPolicy($this->builder);
    }

    #[Test]
    public function itAnswersForEveryRoleFromOneAcl(): void
    {
        $answers = [
            $this->policy->isAllowed('10', self::PRODUCTS),
            $this->policy->isAllowed('20', self::PRODUCTS),
            $this->policy->isAllowed('20', self::ORDERS),
        ];

        self::assertSame([true, false, true], $answers);
        self::assertSame(1, $this->builder->builds());
    }

    #[Test]
    public function itAllowsNothingWithoutAKnownRole(): void
    {
        self::assertFalse($this->policy->isAllowed(null, self::PRODUCTS));
        self::assertFalse($this->policy->isAllowed('', self::PRODUCTS));
        self::assertFalse($this->policy->isAllowed('99', self::PRODUCTS));
    }

    #[Test]
    public function itAsksAboutAnUnknownResourceAsAboutAllResources(): void
    {
        $this->builder->givenRoleHolds('30', []);
        $this->builder->givenRoleHolds('40', [FakeAclBuilder::ALL]);
        $this->policy->_resetState();

        self::assertFalse($this->policy->isAllowed('30', 'Vendor_Gone::resource'));
        self::assertTrue($this->policy->isAllowed('40', 'Vendor_Gone::resource'));
    }

    #[Test]
    public function itReadsTheRolesAgainAfterAReset(): void
    {
        $this->policy->isAllowed('20', self::PRODUCTS);
        $this->builder->givenRoleHolds('20', [self::PRODUCTS]);

        $this->policy->_resetState();

        self::assertTrue($this->policy->isAllowed('20', self::PRODUCTS));
        self::assertSame(2, $this->builder->builds());
    }
}
