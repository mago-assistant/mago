<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Automation\Notification;

use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Service\Acl\AdminAccess;
use MagoAssistant\Mago\Service\Automation\Notification\Recipient;
use MagoAssistant\Mago\Service\Automation\Notification\RecipientResolver;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminDirectory;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAdminsAuthorizationFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Who may read customer data in an automation's email: only active admin users whose role may see customers
 */
final class RecipientResolverTest extends TestCase
{
    private const OWNER = 7;
    private const CUSTOMERS = 'Magento_Customer::manage';

    private FakeAdminDirectory $admins;

    protected function setUp(): void
    {
        $this->admins = (new FakeAdminDirectory())
            ->withAdmin(self::OWNER, 'owner@shop.test', 'Olga Owner')
            ->withAdmin(8, 'Manager@Shop.test', 'Max Manager')
            ->withAdmin(9, 'catalog@shop.test', 'Cathy Catalog')
            ->withAdmin(10, 'former@shop.test', 'Fred Former', false);
    }

    #[Test]
    public function itShowsCustomerDataOnlyToAdminsWhoseRoleMaySeeCustomers(): void
    {
        $recipients = $this->recipients(['manager@shop.test', 'catalog@shop.test', 'agency@example.com']);

        self::assertSame(
            ['owner@shop.test' => true, 'Manager@Shop.test' => true, 'catalog@shop.test' => false, 'agency@example.com' => false],
            array_combine(
                array_map(static fn (Recipient $recipient): string => $recipient->email, $recipients),
                array_map(static fn (Recipient $recipient): bool => $recipient->maySeeCustomerData, $recipients)
            )
        );
    }

    #[Test]
    public function itTreatsADeactivatedAdminLikeAnyOtherAddress(): void
    {
        [, $former] = $this->recipients(['former@shop.test']);

        self::assertFalse($former->maySeeCustomerData);
        self::assertSame('former@shop.test', $former->name);
    }

    #[Test]
    public function itKnowsWhichAdminEachRecipientIsSoOnlyTheOwnerCanAskOn(): void
    {
        $recipients = $this->recipients(['manager@shop.test', 'agency@example.com']);

        self::assertSame([self::OWNER, 8, null], array_map(static fn (Recipient $recipient): ?int => $recipient->adminUserId, $recipients));
    }

    #[Test]
    public function itEmailsTheOwnerOnceWhenTheirAddressIsAlsoListed(): void
    {
        self::assertCount(1, $this->recipients(['OWNER@shop.test']));
    }

    /**
     * @param list<string> $emails
     * @return list<Recipient>
     */
    private function recipients(array $emails): array
    {
        $resolver = new RecipientResolver(
            $this->admins,
            new AdminAccess(new FakeAdminsAuthorizationFactory([
                self::OWNER => [self::CUSTOMERS],
                8 => [self::CUSTOMERS],
                9 => ['Magento_Catalog::products'],
                10 => [self::CUSTOMERS],
            ]))
        );

        return $resolver->emailRecipients(new Automation(
            3,
            self::OWNER,
            'Top customers',
            'scheduled_prompt',
            [],
            Schedule::fromArray(['frequency' => Schedule::DAILY]),
            Recipients::fromArray(['emails' => $emails]),
            [],
            AutomationStatus::Active,
            ''
        ));
    }
}
