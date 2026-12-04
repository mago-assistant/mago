<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\Ai;

use MagoAssistant\Mago\Model\Ai\CompositePromptContributor;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePromptContributor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CompositePromptContributorTest extends TestCase
{
    #[Test]
    public function itContributesNothingWhenNoneIsRegistered(): void
    {
        self::assertSame('', (new CompositePromptContributor())->contribute(5, 7));
    }

    #[Test]
    public function itJoinsWhatContributorsSayInRegistrationOrder(): void
    {
        $composite = new CompositePromptContributor([
            new FakePromptContributor('First.'),
            new FakePromptContributor(''),
            new FakePromptContributor("  Second.\n"),
        ]);

        self::assertSame("First.\n\nSecond.", $composite->contribute(5, 7));
    }

    #[Test]
    public function itContributesNothingWhenEveryoneStaysSilent(): void
    {
        $composite = new CompositePromptContributor([new FakePromptContributor(''), new FakePromptContributor(' ')]);

        self::assertSame('', $composite->contribute(null, 7));
    }

    #[Test]
    public function itPassesTheConversationAndTheAdminToEveryContributor(): void
    {
        $first = new FakePromptContributor('A');
        $second = new FakePromptContributor('B');

        (new CompositePromptContributor([$first, $second]))->contribute(5, 7);

        self::assertSame([[5, 7]], $first->calls);
        self::assertSame([[5, 7]], $second->calls);
    }
}
