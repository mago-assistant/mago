<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Plugin\Framework;

use Magento\Framework\Authorization;
use MagoAssistant\Mago\Plugin\Framework\AnswerForActingAdmin;
use MagoAssistant\Mago\Service\Acl\ActingAdmin;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAclPolicy;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminsAuthorizationFactory;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeRoleLocator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AnswerForActingAdminTest extends TestCase
{
    private const ADMIN_USER_ID = 7;
    private const OTHER_ADMIN_USER_ID = 8;
    private const SESSION_ROLE_ID = 'session-role';

    private ActingAdmin $actingAdmin;
    private AnswerForActingAdmin $plugin;
    private Authorization $magentoAuthorization;

    protected function setUp(): void
    {
        $this->actingAdmin = new ActingAdmin();
        $this->plugin = new AnswerForActingAdmin(
            $this->actingAdmin,
            new FakeAdminsAuthorizationFactory([
                self::ADMIN_USER_ID => ['Magento_Catalog::products'],
                self::OTHER_ADMIN_USER_ID => [],
            ])
        );
        $this->magentoAuthorization = new Authorization(
            new FakeAclPolicy([self::SESSION_ROLE_ID => ['Magento_Sales::sales']]),
            new FakeRoleLocator(self::SESSION_ROLE_ID)
        );
    }

    #[Test]
    public function itLeavesTheCheckToMagentoWhenNoAdminIsActing(): void
    {
        self::assertTrue($this->isAllowed('Magento_Sales::sales'));
        self::assertFalse($this->isAllowed('Magento_Catalog::products'));
    }

    #[Test]
    public function itAnswersForTheActingAdminWhileTheWorkRuns(): void
    {
        $answers = $this->actingAdmin->runAs(self::ADMIN_USER_ID, fn (): array => [
            $this->isAllowed('Magento_Catalog::products'),
            $this->isAllowed('Magento_Sales::sales'),
        ]);

        self::assertSame([true, false], $answers);
    }

    #[Test]
    public function itAllowsNothingForAnAdminThatIsNoLongerActive(): void
    {
        self::assertFalse($this->actingAdmin->runAs(99, fn (): bool => $this->isAllowed('Magento_Catalog::products')));
    }

    #[Test]
    public function itRestoresMagentosCheckWhenTheWorkThrows(): void
    {
        $thrown = null;
        try {
            $this->actingAdmin->runAs(self::ADMIN_USER_ID, static fn () => throw new \RuntimeException('Save failed'));
        } catch (\RuntimeException $exception) {
            $thrown = $exception;
        }

        self::assertNotNull($thrown);
        self::assertNull($this->actingAdmin->adminUserId());
        self::assertTrue($this->isAllowed('Magento_Sales::sales'));
    }

    private function isAllowed(string $resource): bool
    {
        return $this->plugin->aroundIsAllowed(
            $this->magentoAuthorization,
            fn (string $resource, ?string $privilege): bool => $this->magentoAuthorization->isAllowed($resource, $privilege),
            $resource
        );
    }
}
