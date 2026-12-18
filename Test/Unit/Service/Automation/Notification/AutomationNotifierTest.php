<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Automation\Notification;

use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Service\Automation\Notification\AnswerHtml;
use Magento\Framework\Escaper;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Automation\Automation;
use MagoAssistant\Mago\Api\Automation\AutomationStatus;
use MagoAssistant\Mago\Api\Automation\Recipients;
use MagoAssistant\Mago\Api\Automation\RunResult;
use MagoAssistant\Mago\Api\Automation\RunStatus;
use MagoAssistant\Mago\Api\Automation\Schedule;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Automation\Notification\AutomationNotifier;
use MagoAssistant\Mago\Service\Automation\Notification\MarkdownEmail;
use MagoAssistant\Mago\Service\Automation\Notification\Recipient;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeBackendUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChannel;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeRecipientResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Customer data in an automation's email only reaches admin users who may see customers
 */
final class AutomationNotifierTest extends TestCase
{
    private const CONVERSATION_ID = 12;

    private ConversationVault $vault;
    private FakeChannel $channel;
    private string $token;

    protected function setUp(): void
    {
        $this->vault = new ConversationVault();
        $this->vault->beginConversation(self::CONVERSATION_ID);
        $this->token = $this->vault->tokenise('Jan <Jansen>', 'name');
        $this->channel = new FakeChannel();
    }

    #[Test]
    public function itShowsTheRealValueOnlyToARecipientAllowedToSeeCustomers(): void
    {
        $this->notifier([
            new Recipient('manager@shop.test', 'Manager', true),
            new Recipient('agency@example.com', 'agency@example.com', false),
        ])->notify($this->automation(), $this->runResult('Best customer: ' . $this->token));

        [$manager, $agency] = $this->channel->emails();
        self::assertStringContainsString('Best customer: Jan &lt;Jansen&gt;', $manager['html']);
        self::assertStringContainsString('Best customer: [hidden]', $agency['html']);
        self::assertStringNotContainsString('Jansen', $agency['html']);
    }

    #[Test]
    public function onlyTheOwnerGetsALinkToAskMagoAboutTheAnswer(): void
    {
        $this->notifier([
            new Recipient('owner@shop.test', 'Owner', true, 7),
            new Recipient('manager@shop.test', 'Manager', true, 8),
            new Recipient('agency@example.com', 'agency@example.com', false),
        ])->notify($this->automation(), $this->runResult('Sales were up.'));

        self::assertStringEndsWith('mago/automations/view/id/3/follow_up/' . self::CONVERSATION_ID . '/', (string)$this->channel->followUpUrlFor('owner@shop.test'));
        self::assertSame('', $this->channel->followUpUrlFor('manager@shop.test'));
        self::assertSame('', $this->channel->followUpUrlFor('agency@example.com'));
    }

    #[Test]
    public function itPutsOnlyTheSummaryInTheAdminInboxWhenNobodyGetsAnEmail(): void
    {
        $this->notifier([])->notify($this->automation(), $this->runResult('Best customer: ' . $this->token));

        self::assertSame([['subject' => 'Daily briefing · 15 Dec', 'summary' => 'Answered in conversation #12.']], $this->channel->notices());
    }

    #[Test]
    public function itPutsAProblemInTheAdminInboxAsWellAsTheEmail(): void
    {
        $this->notifier([new Recipient('manager@shop.test', 'Manager', true)])->notify(
            $this->automation(),
            new RunResult(RunStatus::NeedsAttention, 'Reviews stopped coming in.', 'Health: something stopped working', 'Reviews stopped coming in.')
        );

        self::assertCount(1, $this->channel->emails());
        self::assertSame([['subject' => 'Health: something stopped working', 'summary' => 'Reviews stopped coming in.', 'isProblem' => true]], $this->channel->notices());
    }

    #[Test]
    public function itKeepsSendingWhenOneRecipientCannotBeReached(): void
    {
        $this->channel->givenUnreachable('down@example.com');

        $sent = $this->notifier([
            new Recipient('down@example.com', 'down@example.com', false),
            new Recipient('manager@shop.test', 'Manager', true),
        ])->notify($this->automation(), $this->runResult('Revenue: €1,234'));

        self::assertSame(['manager@shop.test'], array_column($this->channel->emails(), 'to'));
        self::assertSame('Email to Manager', $sent->describe());
    }

    #[Test]
    public function itSendsNothingForARunWithoutAMessage(): void
    {
        $sent = $this->notifier([new Recipient('manager@shop.test', 'Manager', true)])
            ->notify($this->automation(), new RunResult(RunStatus::NothingToDo, 'Nothing sold out.'));

        self::assertSame(0, $sent->count());
        self::assertSame([], $this->channel->emails());
        self::assertSame([], $this->channel->notices());
    }

    private function runResult(string $message): RunResult
    {
        return new RunResult(RunStatus::Succeeded, 'Answered in conversation #12.', 'Daily briefing · 15 Dec', $message, self::CONVERSATION_ID);
    }

    private function automation(): Automation
    {
        return new Automation(
            3,
            7,
            'Daily briefing',
            'scheduled_prompt',
            [],
            Schedule::fromArray(['frequency' => Schedule::DAILY]),
            Recipients::fromArray([]),
            [],
            AutomationStatus::Active,
            ''
        );
    }

    /**
     * @param list<Recipient> $recipients
     */
    private function notifier(array $recipients): AutomationNotifier
    {
        return new AutomationNotifier(
            new FakeRecipientResolver($recipients),
            $this->channel,
            new AnswerHtml(
                new MarkdownEmail(new Escaper(), new Json()),
                new PrivacyService(new PrivacyFilter($this->vault, new PiiHeuristic()), $this->vault, new PiiHeuristic()),
                new Escaper(),
                new FakeConversationRepository()
            ),
            new PrivacyService(new PrivacyFilter($this->vault, new PiiHeuristic()), $this->vault, new PiiHeuristic()),
            new FakeBackendUrl(),
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic())
        );
    }
}
