<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\Conversation;

use MagoAssistant\Mago\Api\Conversation\ConversationNotWritableException;
use MagoAssistant\Mago\Model\Conversation\CompositePolicy;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationPolicy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CompositePolicyTest extends TestCase
{
    private const ADMIN = 7;

    #[Test]
    public function itListsEveryConversationInTheCallersOrderWhenNoPolicyIsRegistered(): void
    {
        self::assertSame([9, 3, 5], (new CompositePolicy())->filterListed([9, 3, 5], self::ADMIN));
    }

    #[Test]
    public function itAllowsEveryWriteWhenNoPolicyIsRegistered(): void
    {
        (new CompositePolicy())->assertWritable(3, self::ADMIN);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function itHidesWhatOnePolicyHides(): void
    {
        $composite = new CompositePolicy([new FakeConversationPolicy(hidden: [3])]);

        self::assertSame([9, 5], $composite->filterListed([9, 3, 5], self::ADMIN));
    }

    #[Test]
    public function itListsOnlyWhatEveryPolicyLists(): void
    {
        $composite = new CompositePolicy([
            new FakeConversationPolicy(hidden: [3]),
            new FakeConversationPolicy(hidden: [5]),
        ]);

        self::assertSame([9], $composite->filterListed([9, 3, 5], self::ADMIN));
    }

    #[Test]
    public function itIgnoresAnIdThatAPolicyAddsToTheList(): void
    {
        $composite = new CompositePolicy([new FakeConversationPolicy(adds: [42])]);

        self::assertSame([9, 3], $composite->filterListed([9, 3], self::ADMIN));
    }

    #[Test]
    public function itReturnsAPlainListWhateverTheKeysOfTheAnswer(): void
    {
        $composite = new CompositePolicy([new FakeConversationPolicy(hidden: [9])]);

        self::assertSame([0 => 3, 1 => 5], $composite->filterListed([9, 3, 5], self::ADMIN));
    }

    #[Test]
    public function itRefusesAWriteWhenOnePolicyRefuses(): void
    {
        $composite = new CompositePolicy([
            new FakeConversationPolicy(),
            new FakeConversationPolicy(frozen: [3], message: 'This chat is archived.'),
        ]);

        $this->expectException(ConversationNotWritableException::class);
        $this->expectExceptionMessage('This chat is archived.');

        $composite->assertWritable(3, self::ADMIN);
    }

    #[Test]
    public function itAllowsAWriteToAConversationNoPolicyFreezes(): void
    {
        $composite = new CompositePolicy([new FakeConversationPolicy(frozen: [3])]);

        $composite->assertWritable(4, self::ADMIN);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function itPassesTheAdminUserToThePolicies(): void
    {
        $policy = new FakeConversationPolicy();
        $composite = new CompositePolicy([$policy]);

        $composite->filterListed([1], self::ADMIN);
        $composite->assertWritable(1, self::ADMIN);

        self::assertSame([self::ADMIN, self::ADMIN], $policy->adminsSeen);
    }
}
